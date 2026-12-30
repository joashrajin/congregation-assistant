<?php
/**
 * Secure, non-persistent Meeting Workbook import.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Tables;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parse an EPUB from PHP's upload temporary directory and import its weeks.
 *
 * The original upload is never copied into the Media Library or another
 * persistent location. A complete commit stores only its SHA-256 fingerprint
 * and the normalized schedule rows. A partial commit stores a domain-separated
 * fingerprint of only the normalized weeks it inserted, so skipped weeks can
 * be imported later. Preview is deliberately stateless: the browser must
 * re-upload the same file and echo its expected SHA-256 to commit.
 */
final class Schedule_Importer {
	private const MAX_FILE_BYTES           = 12 * 1024 * 1024;
	private const MAX_EXTRACTED_TEXT_BYTES = 20 * 1024 * 1024;
	private const MAX_ARCHIVE_BYTES        = 32 * 1024 * 1024;
	private const MAX_ARCHIVE_ENTRY_BYTES  = 4 * 1024 * 1024;
	private const MAX_ARCHIVE_ENTRIES      = 512;
	private const MAX_SPINE_ENTRIES        = 256;
	private const MAX_EXISTING_WEEKS       = 1000;

	private const MONTHS = array(
		'JANUARY'   => 1,
		'FEBRUARY'  => 2,
		'MARCH'     => 3,
		'APRIL'     => 4,
		'MAY'       => 5,
		'JUNE'      => 6,
		'JULY'      => 7,
		'AUGUST'    => 8,
		'SEPTEMBER' => 9,
		'OCTOBER'   => 10,
		'NOVEMBER'  => 11,
		'DECEMBER'  => 12,
	);

	private const PART_SECTIONS = array( 'treasures', 'ministry', 'living' );
	private const PART_TYPES    = array(
		'talk',
		'gems',
		'bibleReading',
		'conversation',
		'followUp',
		'whatWouldYouSay',
		'makingDisciples',
		'explainingBeliefs',
		'discussion',
		'cbs',
		'localNeeds',
		'song',
		'prayer',
		'openingComments',
		'concludingComments',
		'chairmanTalk',
		'chairman',
		'counselor',
	);

	/**
	 * REST callback payload handler.
	 *
	 * Route contract: POST multipart/form-data to /clm/v1/schedule/import.
	 * Fields are file, mode (preview|commit), year, expectedSha256 (commit
	 * only), and conflictPolicy (commit only). The route must also use
	 * Controller::permission() and wrap this call in Controller::run().
	 *
	 * @param \WP_REST_Request $request Multipart REST request.
	 *
	 * @return array<string,mixed> Preview or commit result.
	 * @throws Domain_Error When the request or workbook is invalid.
	 */
	public static function handle( \WP_REST_Request $request ): array {
		Security::require_cap( 'clm_manage_meeting_program' );
		$fields = self::multipart_fields( $request );

		$mode = strtolower( trim( (string) $fields['mode'] ) );
		if ( ! in_array( $mode, array( 'preview', 'commit' ), true ) ) {
			throw new Domain_Error( 'mode must be preview or commit.' );
		}
		$year = Input::integer( $fields['year'], 2000, 2200, 'year' );

		$expected_hash = strtolower( trim( (string) ( $fields['expectedSha256'] ?? '' ) ) );
		if ( 'commit' === $mode && ! preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
			throw new Domain_Error( 'Commit requires the SHA-256 returned by preview.', 400, 'preview_required' );
		}
		if ( 'preview' === $mode && '' !== $expected_hash ) {
			throw new Domain_Error( 'expectedSha256 is used only for commit.' );
		}
		$conflict_policy = strtolower( trim( (string) ( $fields['conflictPolicy'] ?? 'reject' ) ) );
		if ( ! in_array( $conflict_policy, array( 'reject', 'skip-existing' ), true ) ) {
			throw new Domain_Error( 'conflictPolicy must be reject or skip-existing.' );
		}
		if ( 'preview' === $mode && array_key_exists( 'conflictPolicy', $fields ) ) {
			throw new Domain_Error( 'conflictPolicy is used only for commit.' );
		}

		$file = self::uploaded_file( $request );
		try {
			$source = self::inspect_source( $file );
			if ( 'commit' === $mode && ! hash_equals( $expected_hash, $source['sha256'] ) ) {
				throw new Domain_Error( 'The selected file does not match the preview.', 409, 'file_changed' );
			}

			$text = self::extract_text( $source['path'], $source['format'] );
			try {
				$parsed = Workbook_Parser::parse_text( $text );
			} catch ( Domain_Error $error ) {
				// A refusal that names the week, such as a week heading the parser
				// did not recognize, reaches the administrator unchanged.
				Security::audit( 'schedule.import_parse_failed', 'uploaded_schedule', $source['sha256'], null, 'failure', array( 'error_code' => $error->error_code() ) );
				throw $error;
			} catch ( \InvalidArgumentException $error ) {
				Security::audit( 'schedule.import_parse_failed', 'uploaded_schedule', $source['sha256'], null, 'failure', array( 'error_code' => get_class( $error ) ) );
				throw new Domain_Error( 'The workbook text could not be parsed safely.', 400, 'workbook_invalid' );
			}
			if ( array() === $parsed ) {
				throw new Domain_Error(
					'No meeting weeks were found. Confirm that this is a supported Meeting Workbook.',
					400,
					'workbook_not_recognized'
				);
			}

			$plan  = self::build_plan( $parsed, $year );
			$state = self::existing_state( $plan, $source['sha256'], false );
			if ( 'preview' === $mode ) {
				return self::preview_response( $source, $plan, $state );
			}

			return self::commit( $source, $plan, $conflict_policy );
		} finally {
			// PHP normally removes uploaded temporary files at request shutdown. Do
			// it as soon as parsing finishes so the source has the shortest possible
			// lifetime and cannot be picked up by a later plugin hook.
			if ( is_uploaded_file( $file['tmp_name'] ) ) {
				@unlink( $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- PHP-owned upload tempfiles must be removed directly without a filter redirecting the path.
			}
		}
	}

	/**
	 * Validate the allowlisted scalar multipart fields.
	 *
	 * @param \WP_REST_Request $request Multipart REST request.
	 *
	 * @return array{mode:string,year:string|int,expectedSha256?:string,conflictPolicy?:string} Validated fields.
	 * @throws Domain_Error When the request body violates the multipart contract.
	 */
	private static function multipart_fields( \WP_REST_Request $request ): array {
		$content_type = strtolower( (string) $request->get_header( 'content-type' ) );
		if ( ! str_starts_with( $content_type, 'multipart/form-data;' ) ) {
			throw new Domain_Error( 'Content-Type must be multipart/form-data.', 415, 'unsupported_media_type' );
		}
		$content_length = (int) $request->get_header( 'content-length' );
		if ( $content_length > self::MAX_FILE_BYTES + ( 1024 * 1024 ) ) {
			throw new Domain_Error( 'The upload is too large (12 MB maximum).', 413, 'too_large' );
		}

		$body    = $request->get_body_params();
		$unknown = array_diff( array_keys( $body ), array( 'mode', 'year', 'expectedSha256', 'conflictPolicy' ) );
		if ( $unknown ) {
			throw new Domain_Error( 'The multipart request contains an unknown field.' );
		}
		if ( ! array_key_exists( 'mode', $body ) || ! array_key_exists( 'year', $body ) ) {
			throw new Domain_Error( 'mode and year must be multipart form fields.' );
		}
		foreach ( $body as $value ) {
			if ( ! is_string( $value ) && ! is_int( $value ) ) {
				throw new Domain_Error( 'Multipart fields must be scalar values.' );
			}
		}
		/**
		 * Validated multipart body shape.
		 *
		 * @var array{mode:string,year:string|int,expectedSha256?:string,conflictPolicy?:string} $body
		 */
		return $body;
	}

	/**
	 * Validate and return exactly one PHP-managed HTTP upload.
	 *
	 * @param \WP_REST_Request $request Multipart REST request.
	 *
	 * @return array{name:string,tmp_name:string,error:int,size:int} Validated upload metadata.
	 * @throws Domain_Error When the upload is absent, malformed, or exceeds bounds.
	 */
	private static function uploaded_file( \WP_REST_Request $request ): array {
		$files = $request->get_file_params();
		if ( array_keys( $files ) !== array( 'file' ) || ! is_array( $files['file'] ) ) {
			throw new Domain_Error( 'Exactly one workbook file is required.' );
		}
		$file = $files['file'];
		foreach ( array( 'name', 'tmp_name', 'error', 'size' ) as $key ) {
			if ( ! array_key_exists( $key, $file ) || is_array( $file[ $key ] ) ) {
				throw new Domain_Error( 'The workbook upload is malformed.' );
			}
		}

		$error = (int) $file['error'];
		if ( UPLOAD_ERR_OK !== $error ) {
			if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				throw new Domain_Error( 'The upload is too large (12 MB maximum).', 400, 'upload_failed' );
			}
			if ( UPLOAD_ERR_NO_FILE === $error ) {
				throw new Domain_Error( 'A workbook file is required.', 400, 'upload_failed' );
			}
			throw new Domain_Error( 'The workbook upload did not complete.', 400, 'upload_failed' );
		}

		$name = (string) $file['name'];
		$path = (string) $file['tmp_name'];
		if ( '' === $name || strlen( $name ) > 255 || str_contains( $name, "\0" ) ) {
			throw new Domain_Error( 'The workbook filename is invalid.' );
		}
		if ( '' === $path || is_link( $path ) || ! is_file( $path ) || ! is_uploaded_file( $path ) ) {
			throw new Domain_Error( 'The workbook is not a valid HTTP upload.', 400, 'upload_failed' );
		}
		$size = filesize( $path );
		if ( false === $size || $size < 1 || $size > self::MAX_FILE_BYTES || (int) $file['size'] !== $size ) {
			throw new Domain_Error( 'The workbook size is invalid or exceeds 12 MB.', 413, 'too_large' );
		}

		return array(
			'name'     => $name,
			'tmp_name' => $path,
			'error'    => $error,
			'size'     => (int) $size,
		);
	}

	/**
	 * Verify the upload extension, MIME type, magic bytes, and fingerprint.
	 *
	 * @param array{name:string,tmp_name:string,error:int,size:int} $file Validated upload metadata.
	 *
	 * @return array{path:string,format:string,bytes:int,sha256:string} Inspected source metadata.
	 * @throws Domain_Error When the source type or content is invalid.
	 */
	private static function inspect_source( array $file ): array {
		$extension = strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		if ( 'pdf' === $extension ) {
			throw new Domain_Error( 'PDF workbook import is not supported. Upload an EPUB workbook.', 415, 'unsupported_media_type' );
		}
		if ( 'epub' !== $extension ) {
			throw new Domain_Error( 'Only EPUB workbooks are accepted.', 415, 'unsupported_media_type' );
		}

		$finfo  = new \finfo( FILEINFO_MIME_TYPE );
		$mime   = strtolower( (string) $finfo->file( $file['tmp_name'] ) );
		$handle = fopen( $file['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A bounded read of PHP's upload tempfile requires a stream handle.
		if ( false === $handle ) {
			throw new Domain_Error( 'The uploaded workbook could not be read.', 400, 'upload_failed' );
		}
		$magic = fread( $handle, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Only the eight signature bytes are read.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the bounded upload-tempfile stream above.
		if ( false === $magic ) {
			throw new Domain_Error( 'The uploaded workbook could not be read.', 400, 'upload_failed' );
		}

		$zip_mimes = array(
			'application/epub+zip',
			'application/zip',
			'application/x-zip',
			'application/x-zip-compressed',
			'application/octet-stream',
		);
		if ( ! in_array( $mime, $zip_mimes, true ) || ! str_starts_with( $magic, "PK\x03\x04" ) ) {
			throw new Domain_Error( 'The file is not a valid EPUB.', 415, 'file_type_mismatch' );
		}

		$hash = hash_file( 'sha256', $file['tmp_name'] );
		if ( false === $hash ) {
			throw new Domain_Error( 'The uploaded workbook could not be fingerprinted.', 400, 'upload_failed' );
		}

		return array(
			'path'   => $file['tmp_name'],
			'format' => $extension,
			'bytes'  => $file['size'],
			'sha256' => $hash,
		);
	}

	/**
	 * Extract bounded plain text from a verified workbook source.
	 *
	 * @param string $path   PHP upload temporary-file path.
	 * @param string $format Verified EPUB format.
	 *
	 * @return string Extracted UTF-8 text.
	 * @throws Domain_Error When extraction fails or exceeds safety bounds.
	 */
	private static function extract_text( string $path, string $format ): string {
		if ( 'epub' !== $format ) {
			throw new Domain_Error( 'Only EPUB workbooks are accepted.', 415, 'unsupported_media_type' );
		}
		$text = self::extract_epub_text( $path );

		if ( '' === trim( $text ) ) {
			throw new Domain_Error( 'The workbook contains no readable text.', 400, 'workbook_invalid' );
		}
		if ( strlen( $text ) > self::MAX_EXTRACTED_TEXT_BYTES ) {
			throw new Domain_Error( 'The extracted workbook text is too large.', 413, 'too_large' );
		}
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = wp_check_invalid_utf8( $text, true );
			if ( '' === $text ) {
				throw new Domain_Error( 'The workbook text encoding is invalid.', 400, 'workbook_invalid' );
			}
		}
		return $text;
	}

	/**
	 * Extract bounded visible text from a validated EPUB archive.
	 *
	 * @param string $path PHP upload temporary-file path.
	 *
	 * @return string Extracted UTF-8 text.
	 * @throws Domain_Error When archive structure or content is invalid.
	 */
	private static function extract_epub_text( string $path ): string {
		if ( ! class_exists( \ZipArchive::class ) || ! class_exists( \DOMDocument::class ) ) {
			throw new Domain_Error( 'EPUB import requires the PHP ZIP and DOM extensions.', 503, 'parser_unavailable' );
		}

		$zip    = new \ZipArchive();
		$result = $zip->open( $path, \ZipArchive::RDONLY );
		if ( true !== $result ) {
			throw new Domain_Error( 'The EPUB archive could not be opened.', 400, 'workbook_invalid' );
		}
		try {
			self::validate_archive( $zip );
			$first = $zip->statIndex( 0 );
			if ( ! is_array( $first )
				|| 'mimetype' !== ( $first['name'] ?? '' )
				|| (int) ( $first['comp_method'] ?? -1 ) !== \ZipArchive::CM_STORE
				|| 'application/epub+zip' !== trim( self::zip_entry( $zip, 'mimetype', 64 ) )
			) {
				throw new Domain_Error( 'The archive does not have a valid EPUB mimetype entry.', 400, 'workbook_invalid' );
			}

			$container       = self::zip_entry( $zip, 'META-INF/container.xml', 262144 );
			$container_doc   = self::xml_document( $container );
			$container_xpath = new \DOMXPath( $container_doc );
			$rootfiles       = $container_xpath->query( '//*[local-name()="rootfile"]/@full-path' );
			$opf_path        = $rootfiles instanceof \DOMNodeList && $rootfiles->length > 0
				? trim( (string) $rootfiles->item( 0 )?->nodeValue )
				: '';
			$opf_path        = self::archive_path( '', $opf_path );

			$opf      = self::zip_entry( $zip, $opf_path, 1048576 );
			$opf_doc  = self::xml_document( $opf );
			$xpath    = new \DOMXPath( $opf_doc );
			$manifest = array();
			$items    = $xpath->query( '//*[local-name()="manifest"]/*[local-name()="item"]' );
			if ( ! $items instanceof \DOMNodeList || $items->length > self::MAX_ARCHIVE_ENTRIES ) {
				throw new Domain_Error( 'The EPUB manifest is invalid or too large.', 400, 'workbook_invalid' );
			}
			foreach ( $items as $item ) {
				if ( ! $item instanceof \DOMElement ) {
					continue;
				}
				$id   = trim( $item->getAttribute( 'id' ) );
				$href = trim( $item->getAttribute( 'href' ) );
				if ( '' === $id || strlen( $id ) > 190 || isset( $manifest[ $id ] ) ) {
					throw new Domain_Error( 'The EPUB manifest contains an invalid item.', 400, 'workbook_invalid' );
				}
				$manifest[ $id ] = self::archive_path( dirname( $opf_path ), $href );
			}

			$spine = $xpath->query( '//*[local-name()="spine"]/*[local-name()="itemref"]' );
			if ( ! $spine instanceof \DOMNodeList || 0 === $spine->length || $spine->length > self::MAX_SPINE_ENTRIES ) {
				throw new Domain_Error( 'The EPUB spine is empty or too large.', 400, 'workbook_invalid' );
			}

			$chunks = array();
			$seen   = array();
			$total  = 0;
			foreach ( $spine as $itemref ) {
				if ( ! $itemref instanceof \DOMElement ) {
					continue;
				}
				$idref = trim( $itemref->getAttribute( 'idref' ) );
				if ( '' === $idref || ! isset( $manifest[ $idref ] ) ) {
					throw new Domain_Error( 'The EPUB spine references missing content.', 400, 'workbook_invalid' );
				}
				$entry = $manifest[ $idref ];
				if ( isset( $seen[ $entry ] ) ) {
					continue;
				}
				$seen[ $entry ] = true;
				$xhtml          = self::zip_entry( $zip, $entry, self::MAX_ARCHIVE_ENTRY_BYTES );
				$chunk          = self::xhtml_text( $xhtml );
				$total         += strlen( $chunk );
				if ( $total > self::MAX_EXTRACTED_TEXT_BYTES ) {
					throw new Domain_Error( 'The EPUB expands to too much text.', 413, 'too_large' );
				}
				if ( '' !== $chunk ) {
					$chunks[] = $chunk;
				}
			}

			$text = trim( implode( "\n\n", $chunks ) );
			if ( '' === $text ) {
				throw new Domain_Error( 'The EPUB has no readable spine content.', 400, 'workbook_invalid' );
			}
			return $text;
		} finally {
			$zip->close();
		}
	}

	/**
	 * Validate EPUB archive entry counts, paths, types, sizes, and ratios.
	 *
	 * @param \ZipArchive $zip Open EPUB archive.
	 *
	 * @throws Domain_Error When any archive safety invariant fails.
	 */
	private static function validate_archive( \ZipArchive $zip ): void {
		$file_count = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- numFiles is the native ZipArchive API property.
		if ( $file_count < 3 || $file_count > self::MAX_ARCHIVE_ENTRIES ) {
			throw new Domain_Error( 'The EPUB contains an unexpected number of files.', 400, 'workbook_invalid' );
		}
		$total = 0;
		$names = array();
		for ( $index = 0; $index < $file_count; ++$index ) {
			$stat = $zip->statIndex( $index );
			if ( ! is_array( $stat ) ) {
				throw new Domain_Error( 'The EPUB directory is invalid.', 400, 'workbook_invalid' );
			}
			$name            = (string) ( $stat['name'] ?? '' );
			$normalized_name = strtolower( self::archive_path( '', $name ) );
			if ( isset( $names[ $normalized_name ] ) ) {
				throw new Domain_Error( 'The EPUB contains ambiguous duplicate paths.', 400, 'workbook_invalid' );
			}
			$names[ $normalized_name ] = true;
			$size                      = (int) ( $stat['size'] ?? -1 );
			$compressed                = (int) ( $stat['comp_size'] ?? -1 );
			$is_directory              = str_ends_with( $name, '/' );
			if ( $size < 0 || $compressed < 0 || ( ! $is_directory && $size > self::MAX_ARCHIVE_ENTRY_BYTES ) ) {
				throw new Domain_Error( 'An EPUB entry is too large.', 413, 'too_large' );
			}
			$total += $size;
			if ( $total > self::MAX_ARCHIVE_BYTES ) {
				throw new Domain_Error( 'The EPUB expands beyond the 32 MB safety limit.', 413, 'too_large' );
			}
			if ( $size > 1048576 && 0 < $compressed && ( $size / $compressed ) > 200 ) {
				throw new Domain_Error( 'The EPUB has an unsafe compression ratio.', 400, 'workbook_invalid' );
			}

			$opsys      = 0;
			$attributes = 0;
			if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes ) ) {
				$type = ( $attributes >> 16 ) & 0170000;
				if ( 0 !== $type && 0100000 !== $type && ! ( $is_directory && 0040000 === $type ) ) {
					throw new Domain_Error( 'The EPUB contains a special filesystem entry.', 400, 'workbook_invalid' );
				}
			}
		}
	}

	/**
	 * Read one bounded required archive entry.
	 *
	 * @param \ZipArchive $zip       Open EPUB archive.
	 * @param string      $name      Normalized entry path.
	 * @param int         $max_bytes Maximum uncompressed bytes.
	 *
	 * @return string Entry content.
	 * @throws Domain_Error When the entry is missing, oversized, or unreadable.
	 */
	private static function zip_entry( \ZipArchive $zip, string $name, int $max_bytes ): string {
		$index = $zip->locateName( $name );
		if ( false === $index ) {
			throw new Domain_Error( 'The EPUB is missing required content.', 400, 'workbook_invalid' );
		}
		$stat = $zip->statIndex( $index );
		if ( ! is_array( $stat ) || (int) ( $stat['size'] ?? -1 ) < 0 || (int) $stat['size'] > $max_bytes ) {
			throw new Domain_Error( 'An EPUB content file is too large.', 413, 'too_large' );
		}
		$content = $zip->getFromIndex( $index, $max_bytes + 1 );
		if ( false === $content || strlen( $content ) > $max_bytes ) {
			throw new Domain_Error( 'An EPUB content file could not be read safely.', 400, 'workbook_invalid' );
		}
		return $content;
	}

	/**
	 * Parse XML with network access and custom entities disabled.
	 *
	 * @param string $xml XML document text.
	 *
	 * @return \DOMDocument Parsed document.
	 * @throws Domain_Error When declarations or XML structure are unsafe.
	 */
	private static function xml_document( string $xml ): \DOMDocument {
		if ( str_contains( strtoupper( $xml ), '<!DOCTYPE' ) || str_contains( strtoupper( $xml ), '<!ENTITY' ) ) {
			throw new Domain_Error( 'EPUB XML must not declare external or custom entities.', 400, 'workbook_invalid' );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			$loaded = $document->loadXML( $xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		if ( ! $loaded ) {
			throw new Domain_Error( 'EPUB XML is invalid.', 400, 'workbook_invalid' );
		}
		return $document;
	}

	/**
	 * Normalize an EPUB path and reject archive-root escapes.
	 *
	 * @param string $base Base entry directory.
	 * @param string $path Candidate relative entry path.
	 *
	 * @return string Normalized archive path.
	 * @throws Domain_Error When the path is malformed or escapes the archive root.
	 */
	private static function archive_path( string $base, string $path ): string {
		if ( '' === $path || strlen( $path ) > 512 || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) ) {
			throw new Domain_Error( 'The EPUB contains an invalid archive path.', 400, 'workbook_invalid' );
		}
		$path = rawurldecode( explode( '#', explode( '?', $path, 2 )[0], 2 )[0] );
		if ( '' === $path || strlen( $path ) > 512 || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z][A-Za-z0-9+.-]*:/', $path ) ) {
			throw new Domain_Error( 'The EPUB contains an unsafe archive path.', 400, 'workbook_invalid' );
		}
		$joined = ( '' !== $base && '.' !== $base ? trim( $base, '/' ) . '/' : '' ) . $path;
		$parts  = array();
		foreach ( explode( '/', $joined ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				if ( array() === $parts ) {
					throw new Domain_Error( 'An EPUB path escapes the archive root.', 400, 'workbook_invalid' );
				}
				array_pop( $parts );
				continue;
			}
			$parts[] = $part;
		}
		if ( array() === $parts ) {
			throw new Domain_Error( 'The EPUB contains an empty archive path.', 400, 'workbook_invalid' );
		}
		return implode( '/', $parts );
	}

	/**
	 * Parse one EPUB XHTML document and return only visible text.
	 *
	 * @param string $xhtml XHTML document text.
	 *
	 * @return string Normalized visible text.
	 * @throws Domain_Error When document declarations or structure are unsafe.
	 */
	private static function xhtml_text( string $xhtml ): string {
		// The ordinary HTML5 doctype is inert and common in EPUB3. Strip that
		// exact declaration, then reject every other DTD/entity form so libxml
		// cannot be directed at network or local-file resources.
		$xhtml = preg_replace( '/<!DOCTYPE\s+html\s*>/iu', '', $xhtml ) ?? $xhtml;
		if ( str_contains( strtoupper( $xhtml ), '<!DOCTYPE' ) || str_contains( strtoupper( $xhtml ), '<!ENTITY' ) ) {
			throw new Domain_Error( 'An EPUB document contains a custom entity declaration.', 400, 'workbook_invalid' );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			$loaded = $document->loadHTML( $xhtml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		if ( ! $loaded ) {
			throw new Domain_Error( 'An EPUB content document is invalid.', 400, 'workbook_invalid' );
		}
		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		if ( null === $body ) {
			$body = $document->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- documentElement is the native DOMDocument API property.
		}
		if ( ! $body instanceof \DOMNode ) {
			return '';
		}
		$out = '';
		self::append_visible_text( $body, $out );
		$split_lines = preg_split( '/\R/u', $out );
		$lines       = is_array( $split_lines ) ? $split_lines : array();
		$lines       = array_values(
			array_filter(
				array_map(
					static fn( string $line ): string => trim( preg_replace( '/\s+/u', ' ', $line ) ?? '' ),
					$lines
				),
				static fn( string $line ): bool => '' !== $line
			)
		);
		return implode( "\n", $lines );
	}

	/**
	 * Append visible DOM text while respecting extraction bounds.
	 *
	 * @param \DOMNode $node Current DOM node.
	 * @param string   $out  Accumulated text, updated in place.
	 *
	 * @throws Domain_Error When visible text exceeds the extraction bound.
	 */
	private static function append_visible_text( \DOMNode $node, string &$out ): void {
		if ( $node instanceof \DOMText ) {
			$out .= $node->nodeValue ?? ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- nodeValue is the native DOM API property.
			if ( strlen( $out ) > self::MAX_EXTRACTED_TEXT_BYTES ) {
				throw new Domain_Error( 'The EPUB expands to too much text.', 413, 'too_large' );
			}
			return;
		}
		$tag = $node instanceof \DOMElement ? strtolower( $node->tagName ) : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- tagName is the native DOMElement API property.
		if ( in_array( $tag, array( 'script', 'style', 'noscript', 'svg', 'math' ), true ) ) {
			return;
		}
		$blocks = array( 'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'br', 'td', 'tr', 'section', 'article' );
		if ( in_array( $tag, $blocks, true ) ) {
			$out .= "\n";
		}
		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- childNodes is the native DOMNode API property.
			self::append_visible_text( $child, $out );
		}
		if ( in_array( $tag, $blocks, true ) ) {
			$out .= "\n";
		}
	}

	/**
	 * Build a chronologically validated persistence plan from parsed weeks.
	 *
	 * @param array<int,array{weekDate:string,startYear?:int|null,bibleReading:string,parts:array<int,array<string,mixed>>}> $parsed    Parsed workbook weeks.
	 * @param int                                                                                                            $base_year Initial workbook year.
	 *
	 * @return list<array<string,mixed>> Validated import plan.
	 * @throws Domain_Error When parsed weeks violate workbook invariants.
	 */
	private static function build_plan( array $parsed, int $base_year ): array {
		if ( count( $parsed ) > 24 ) {
			throw new Domain_Error( 'A workbook may contain at most 24 weeks.', 413, 'too_large' );
		}
		$plan                  = array();
		$previous_start_month  = null;
		$previous_meeting_date = null;
		$start_year            = $base_year;
		$seen_dates            = array();
		foreach ( $parsed as $week ) {
			$source_label    = Input::text( $week['weekDate'] ?? '', 100, 'weekDate', true );
			$range           = self::meeting_date( $source_label, $start_year, $previous_start_month );
			$schedule_period = Schedule_Period::for_week(
				array(
					'weekDate' => $range['label'],
					'month'    => $range['month'],
					'year'     => $range['year'],
				)
			);
			if (
				null === $schedule_period
				|| $range['year'] < 2000
				|| $range['year'] > 2200
				|| $range['startYear'] < 2000
				|| $range['startYear'] > 2200
				|| $schedule_period['year'] < 2000
				|| $schedule_period['year'] > 2200
			) {
				throw new Domain_Error( 'A workbook week is outside the supported year range.', 400, 'workbook_invalid' );
			}
			$stated_year = $week['startYear'] ?? null;
			if ( null !== $stated_year && $stated_year !== $range['startYear'] ) {
				// The heading states its year, e.g. "DECEMBER 28, 2026–JANUARY 3, 2027";
				// the entered year put it in another one, so every week would be off.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is built from allowlisted month names and digits, the years are integers, and the exception is serialized as JSON.
				throw new Domain_Error( sprintf( 'The workbook puts %1$s in %2$d, but the year entered puts it in %3$d. Set "Calendar year of first week" to %4$d and preview again.', $source_label, $stated_year, $range['startYear'], $base_year + ( $stated_year - $range['startYear'] ) ), 400, 'workbook_year_mismatch' );
			}
			$start_year           = $range['startYear'];
			$previous_start_month = $range['startMonth'];
			if ( isset( $seen_dates[ $range['iso'] ] ) ) {
				throw new Domain_Error( 'The workbook contains the same meeting date more than once.', 400, 'workbook_invalid' );
			}
			if ( null !== $previous_meeting_date && $range['iso'] <= $previous_meeting_date ) {
				throw new Domain_Error( 'Workbook weeks must be in chronological order.', 400, 'workbook_invalid' );
			}
			$seen_dates[ $range['iso'] ] = true;
			$previous_meeting_date       = $range['iso'];

			$bible_reading = Input::text( $week['bibleReading'] ?? '', 200, 'bibleReading', true );
			$parts         = $week['parts'] ?? null;
			if ( ! is_array( $parts ) || array_is_list( $parts ) === false || array() === $parts || count( $parts ) > 64 ) {
				throw new Domain_Error( 'Each workbook week must contain between 1 and 64 parts.', 400, 'workbook_invalid' );
			}
			$normalized_parts  = array_map( array( self::class, 'normalize_part' ), $parts );
			$placeholder_count = count(
				array_filter(
					$normalized_parts,
					static fn( array $part ): bool => true === $part['isPlaceholder']
				)
			);
			$plan[]            = array(
				'weekDate'         => $range['label'],
				'sourceWeekDate'   => $source_label,
				'meetingDate'      => $range['iso'],
				'bibleReading'     => $bible_reading,
				'month'            => $range['month'],
				'year'             => $range['year'],
				'workbookMonth'    => $range['startMonth'],
				'workbookYear'     => $range['startYear'],
				'parts'            => $normalized_parts,
				'partCount'        => count( $normalized_parts ),
				'placeholderCount' => $placeholder_count,
			);
		}
		return $plan;
	}

	/**
	 * Resolve a workbook date range to its configured midweek meeting date.
	 *
	 * @param string   $label                Workbook date-range label.
	 * @param int      $current_year         Current inferred workbook year.
	 * @param int|null $previous_start_month Previous range start month.
	 *
	 * @return array{label:string,iso:string,month:int,year:int,startMonth:int,startYear:int} Resolved meeting date.
	 * @throws Domain_Error When the range is invalid or has no configured meeting day.
	 */
	private static function meeting_date( string $label, int $current_year, ?int $previous_start_month ): array {
		$months = implode( '|', array_keys( self::MONTHS ) );
		if ( 1 !== preg_match(
			'/^(' . $months . ')\s*(\d{1,2})\s*[-\x{2013}\x{2014}]\s*(?:(' . $months . ')\s*)?(\d{1,2})$/iu',
			$label,
			$match
		) ) {
			throw new Domain_Error( 'A workbook week has an unrecognized date range.', 400, 'workbook_invalid' );
		}
		$start_month_name = strtoupper( $match[1] );
		$start_month      = self::MONTHS[ $start_month_name ];
		if ( null !== $previous_start_month && $start_month < $previous_start_month && ( $previous_start_month - $start_month ) > 6 ) {
			++$current_year;
		}
		$end_month_name = '' !== $match[3] ? strtoupper( $match[3] ) : $start_month_name;
		$end_month      = self::MONTHS[ $end_month_name ];
		$end_year       = $end_month < $start_month ? $current_year + 1 : $current_year;
		$timezone       = new \DateTimeZone( 'UTC' );
		$start          = \DateTimeImmutable::createFromFormat( '!Y-n-j', sprintf( '%d-%d-%d', $current_year, $start_month, (int) $match[2] ), $timezone );
		$end            = \DateTimeImmutable::createFromFormat( '!Y-n-j', sprintf( '%d-%d-%d', $end_year, $end_month, (int) $match[4] ), $timezone );
		if ( ! $start || ! $end
			|| (int) $start->format( 'n' ) !== $start_month
			|| (int) $start->format( 'j' ) !== (int) $match[2]
			|| (int) $end->format( 'n' ) !== $end_month
			|| (int) $end->format( 'j' ) !== (int) $match[4]
			|| $end < $start
			|| (int) $start->diff( $end )->days > 7
		) {
			throw new Domain_Error( 'A workbook week contains an invalid date range.', 400, 'workbook_invalid' );
		}

		$profile         = Congregation_Profile::values();
		$meeting_weekday = Congregation_Profile::weekday_iso( (string) $profile['midweekMeetingDay'] );
		$meeting         = $start;
		for ( $days = 0; $days <= 7 && $meeting <= $end; ++$days ) {
			if ( (string) $meeting_weekday === $meeting->format( 'N' ) ) {
				$month_name = array_search( (int) $meeting->format( 'n' ), self::MONTHS, true );
				return array(
					'label'      => $month_name . ' ' . $meeting->format( 'j' ),
					'iso'        => $meeting->format( 'Y-m-d' ),
					'month'      => (int) $meeting->format( 'n' ),
					'year'       => (int) $meeting->format( 'Y' ),
					'startMonth' => $start_month,
					'startYear'  => $current_year,
				);
			}
			$meeting = $meeting->modify( '+1 day' );
		}
		$meeting_day = Congregation_Profile::weekday_label( (string) $profile['midweekMeetingDay'] );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Profile weekday labels are allowlisted and the exception is serialized as JSON.
		throw new Domain_Error( sprintf( 'A workbook week does not contain the configured %s meeting date.', $meeting_day ), 400, 'workbook_invalid' );
	}

	/**
	 * Normalize one parsed meeting-program part.
	 *
	 * @param array<string,mixed> $part Parsed workbook part.
	 * @return array<string,mixed> Validated domain input.
	 * @throws Domain_Error When the parsed part is invalid.
	 */
	private static function normalize_part( array $part ): array {
		$allowed = array( 'section', 'partNumber', 'title', 'duration', 'partType', 'requiresAssistant', 'minRating', 'songNumber', 'isPlaceholder', 'studyPoint' );
		$unknown = array_diff( array_keys( $part ), $allowed );
		if ( $unknown ) {
			throw new Domain_Error( 'A parsed workbook part contains an unknown field.', 400, 'workbook_invalid' );
		}
		$duration = $part['duration'] ?? null;
		$song     = $part['songNumber'] ?? null;
		return array(
			'section'           => Input::enum( $part['section'] ?? '', self::PART_SECTIONS, 'section' ),
			'partNumber'        => Input::integer( $part['partNumber'] ?? null, 0, 100, 'partNumber' ),
			'title'             => Input::text( $part['title'] ?? '', 500, 'title', true ),
			'duration'          => null === $duration || '' === $duration ? null : Input::integer( $duration, 0, 600, 'duration' ),
			'partType'          => Input::enum( $part['partType'] ?? '', self::PART_TYPES, 'partType' ),
			'requiresAssistant' => Input::boolean( $part['requiresAssistant'] ?? false, 'requiresAssistant' ),
			'minRating'         => Input::integer( $part['minRating'] ?? 1, 1, 5, 'minRating' ),
			'songNumber'        => null === $song || '' === $song ? null : Input::integer( $song, 1, 999, 'songNumber' ),
			'isPlaceholder'     => Input::boolean( $part['isPlaceholder'] ?? false, 'isPlaceholder' ),
			'studyPoint'        => Schedule::study_point_value( $part['studyPoint'] ?? null ),
		);
	}

	/**
	 * Find duplicate files and conflicting week dates for a plan.
	 *
	 * @param array<int,array<string,mixed>> $plan       Validated import plan.
	 * @param string                         $sha256     Source fingerprint.
	 * @param bool                           $for_update Whether rows should be locked for commit.
	 *
	 * @return array{duplicateFile:bool,conflicts:list<array<string,mixed>>} Existing-state result.
	 * @throws \RuntimeException When database state cannot be read completely and safely.
	 */
	private static function existing_state( array $plan, string $sha256, bool $for_update ): array {
		global $wpdb;
		$weeks     = Tables::name( 'meeting_weeks' );
		$duplicate = self::uploaded_fingerprint_exists( $sha256, $for_update );

		$years        = array_values(
			array_unique(
				array_reduce(
					$plan,
					static function ( array $years, array $week ): array {
						$year    = (int) $week['year'];
						$years[] = $year;
						if ( $year > 2000 ) {
							$years[] = $year - 1;
						}
						return $years;
					},
					array()
				)
			)
		);
		$placeholders = implode( ',', array_fill( 0, count( $years ), '%d' ) );
		$args         = array_merge( array( $weeks ), $years, array( self::MAX_EXISTING_WEEKS + 1 ) );
		$query        = $for_update
			? "SELECT id,week_date,bible_reading,month,year FROM %i WHERE year IN ($placeholders) ORDER BY year,BINARY id LIMIT %d FOR UPDATE"
			: "SELECT id,week_date,bible_reading,month,year FROM %i WHERE year IN ($placeholders) ORDER BY year,BINARY id LIMIT %d";
		Db::clear_error();
		$existing = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Query is selected from two fixed strings; variadic arguments contain the generated IN-list values and overflow sentinel.
			$wpdb->prepare( $query, ...$args ),
			ARRAY_A
		);
		if (
			Db::has_error()
			|| ! is_array( $existing )
			|| ! array_is_list( $existing )
			|| count( $existing ) > self::MAX_EXISTING_WEEKS
		) {
			throw new \RuntimeException( 'Existing meeting weeks could not be read safely for schedule import.' );
		}
		$by_iso   = array();
		$by_label = array();
		foreach ( $existing as $row ) {
			if (
				! is_array( $row )
				|| ! self::is_valid_stored_id( $row['id'] ?? null )
				|| ! is_string( $row['week_date'] ?? null )
				|| '' === trim( $row['week_date'] )
				|| strlen( $row['week_date'] ) > 100
				|| ! is_string( $row['bible_reading'] ?? null )
				|| strlen( $row['bible_reading'] ) > 200
				|| ! self::is_valid_stored_integer( $row['month'] ?? null, 1, 12 )
				|| ! self::is_valid_stored_integer( $row['year'] ?? null, 2000, 2200 )
			) {
				throw new \RuntimeException( 'Existing meeting weeks have an invalid database shape.' );
			}
			$iso = self::existing_meeting_iso( $row );
			if ( null !== $iso ) {
				$by_iso[ $iso ] = $row;
			}
			$by_label[ (int) $row['year'] . '|' . strtoupper( trim( (string) $row['week_date'] ) ) ] = $row;
		}

		$conflicts = array();
		foreach ( $plan as $week ) {
			$row = $by_iso[ $week['meetingDate'] ]
				?? $by_label[ $week['year'] . '|' . strtoupper( $week['weekDate'] ) ]
				?? null;
			if ( is_array( $row ) ) {
				$conflicts[] = array(
					'weekDate'    => $week['weekDate'],
					'meetingDate' => $week['meetingDate'],
					'existingId'  => (string) $row['id'],
				);
			}
		}
		return array(
			'duplicateFile' => $duplicate,
			'conflicts'     => $conflicts,
		);
	}

	/**
	 * Determine whether an import fingerprint has already been committed.
	 *
	 * @param string $fingerprint SHA-256 import fingerprint.
	 * @param bool   $for_update  Whether the matching row should be locked.
	 * @throws \RuntimeException When fingerprint state cannot be read safely.
	 */
	private static function uploaded_fingerprint_exists( string $fingerprint, bool $for_update ): bool {
		global $wpdb;
		$uploads = Tables::name( 'uploaded_schedules' );
		Db::clear_error();
		$id = $for_update
			? $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE file_sha256 = %s LIMIT 1 FOR UPDATE', $uploads, $fingerprint ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE file_sha256 = %s LIMIT 1', $uploads, $fingerprint ) );
		if ( Db::has_error() || ( null !== $id && ! self::is_valid_stored_id( $id ) ) ) {
			throw new \RuntimeException( 'Uploaded schedule fingerprints could not be read safely.' );
		}
		return null !== $id;
	}

	/**
	 * Validate an identifier returned from plugin-owned schedule tables.
	 *
	 * @param mixed $id Raw database value.
	 */
	private static function is_valid_stored_id( mixed $id ): bool {
		return is_string( $id )
			&& '' !== $id
			&& trim( $id ) === $id
			&& strlen( $id ) <= 64
			&& 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $id );
	}

	/**
	 * Validate an integer returned by wpdb without accepting lossy casts.
	 *
	 * @param mixed $value Raw database value.
	 * @param int   $min   Inclusive minimum.
	 * @param int   $max   Inclusive maximum.
	 */
	private static function is_valid_stored_integer( mixed $value, int $min, int $max ): bool {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]+$/', $value ) ) ) {
			return false;
		}
		$integer = (int) $value;
		return $integer >= $min && $integer <= $max;
	}

	/**
	 * Resolve a stored meeting-week row to an ISO date.
	 *
	 * @param array<string,mixed> $row Stored meeting-week row.
	 *
	 * @return string|null ISO meeting date, or null when unresolved.
	 */
	private static function existing_meeting_iso( array $row ): ?string {
		$label  = trim( (string) ( $row['week_date'] ?? '' ) );
		$year   = (int) ( $row['year'] ?? 0 );
		$months = implode( '|', array_keys( self::MONTHS ) );
		if ( 1 === preg_match( '/^(' . $months . ')\s*\d{1,2}\s*[-\x{2013}\x{2014}]/iu', $label ) ) {
			try {
				return self::meeting_date( $label, $year, null )['iso'];
			} catch ( Domain_Error ) {
				return null;
			}
		}
		if ( 1 === preg_match( '/^(' . $months . ')\s*(\d{1,2})$/iu', $label, $match ) ) {
			$month        = self::MONTHS[ strtoupper( $match[1] ) ];
			$stored_month = (int) ( $row['month'] ?? $month );
			if ( $month < $stored_month && ( $stored_month - $month ) > 6 ) {
				++$year;
			}
			$date = \DateTimeImmutable::createFromFormat( '!Y-n-j', $year . '-' . $month . '-' . (int) $match[2], new \DateTimeZone( 'UTC' ) );
			if ( $date && (int) $date->format( 'n' ) === $month && (int) $date->format( 'j' ) === (int) $match[2] ) {
				return $date->format( 'Y-m-d' );
			}
		}
		return Schedule::week_iso_for_rules( $row );
	}

	/**
	 * Build a stateless preview response.
	 *
	 * @param array{path:string,format:string,bytes:int,sha256:string}      $source Inspected source metadata.
	 * @param array<int,array<string,mixed>>                                $plan   Validated import plan.
	 * @param array{duplicateFile:bool,conflicts:list<array<string,mixed>>} $state  Existing-state result.
	 *
	 * @return array<string,mixed> Preview response.
	 */
	private static function preview_response( array $source, array $plan, array $state ): array {
		$parts             = array_sum( array_column( $plan, 'partCount' ) );
		$placeholders      = array_sum( array_column( $plan, 'placeholderCount' ) );
		$conflicting_dates = array_fill_keys( array_column( $state['conflicts'], 'meetingDate' ), true );
		$new_week_count    = count( $plan ) - count( $conflicting_dates );
		return array(
			'mode'              => 'preview',
			'sha256'            => $source['sha256'],
			'format'            => $source['format'],
			'bytes'             => $source['bytes'],
			'workbookMonth'     => $plan[0]['workbookMonth'],
			'workbookYear'      => $plan[0]['workbookYear'],
			'weekCount'         => count( $plan ),
			'partCount'         => $parts,
			'placeholderCount'  => $placeholders,
			'duplicateFile'     => $state['duplicateFile'],
			'conflicts'         => $state['conflicts'],
			'existingWeekCount' => count( $conflicting_dates ),
			'newWeekCount'      => $new_week_count,
			'canCommit'         => ! $state['duplicateFile'] && 0 < $new_week_count,
			'weeks'             => array_map(
				static function ( array $week ) use ( $conflicting_dates ): array {
					return array(
						'weekDate'         => $week['weekDate'],
						'sourceWeekDate'   => $week['sourceWeekDate'],
						'meetingDate'      => $week['meetingDate'],
						'bibleReading'     => $week['bibleReading'],
						'month'            => $week['month'],
						'year'             => $week['year'],
						'partCount'        => $week['partCount'],
						'placeholderCount' => $week['placeholderCount'],
						'alreadyExists'    => isset( $conflicting_dates[ $week['meetingDate'] ] ),
						'parts'            => $week['parts'],
					);
				},
				$plan
			),
		);
	}

	/**
	 * Persist a verified plan under the site import mutex. A mandatory
	 * audit-write failure is propagated as a RuntimeException.
	 *
	 * @param array{path:string,format:string,bytes:int,sha256:string} $source          Inspected source metadata.
	 * @param array<int,array<string,mixed>>                           $plan            Validated import plan.
	 * @param string                                                   $conflict_policy Existing-week policy.
	 *
	 * @return array<string,mixed> Commit response.
	 * @throws Domain_Error When the mutex, duplicate, or conflict checks fail.
	 */
	private static function commit( array $source, array $plan, string $conflict_policy ): array {
		global $wpdb;
		return Access::with_provisioning_lock(
			static function () use ( $wpdb, $source, $plan, $conflict_policy ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				$groups = Security::current_user_groups();
				if ( array() === $groups ) {
					throw new Domain_Error( 'An active group assignment is required.', 403, 'group_forbidden' );
				}
				foreach ( $groups as $group_id ) {
					Security::require_group( $group_id, Capabilities::MANAGE_MEETING_PROGRAM );
				}

				$preferences              = Settings::ui_preferences();
				$archived_periods         = array_fill_keys( $preferences['scheduleArchivedMonths'], true );
				$archived_support_periods = array_fill_keys( $preferences['supportArchivedMonths'], true );
				$lock_name                = Db::advisory_lock_name( 'clm_schedule_', 40, 'schedule-import' );

				return Db::with_advisory_lock(
					$lock_name,
					5,
					static fn(): array => Support_Digest_Lock::with(
						static fn(): array => Db::transaction(
							static function () use ( $wpdb, $source, $plan, $conflict_policy, $archived_periods, $archived_support_periods ): array {
							$state = self::existing_state( $plan, $source['sha256'], true );
							if ( $state['duplicateFile'] ) {
								throw new Domain_Error( 'This exact workbook has already been imported.', 409, 'duplicate_import' );
							}
							if ( array() !== $state['conflicts'] && 'skip-existing' !== $conflict_policy ) {
								throw new Domain_Error( 'One or more meeting weeks already exist. Refresh the preview.', 409, 'week_conflict' );
							}
							[ $import_plan, $skipped_weeks ]  = self::partition_existing_weeks( $plan, $state['conflicts'] );
							[ $import_plan, $archived_weeks ] = self::partition_archived_schedule_weeks( $import_plan, $archived_periods );
							if ( array() !== $archived_weeks && 'skip-existing' !== $conflict_policy ) {
								throw new Domain_Error( 'Restore archived schedule months before importing meeting weeks into them.', 409, 'schedule_month_archived' );
							}
							$skipped_weeks                            = array_merge( $skipped_weeks, $archived_weeks );
							[ $import_plan, $archived_support_weeks ] = self::partition_archived_support_weeks( $import_plan, $archived_support_periods );
							if ( array() !== $archived_support_weeks && 'skip-existing' !== $conflict_policy ) {
								throw new Domain_Error( 'Restore archived Support Roster months before importing meeting weeks into them.', 409, 'support_month_archived' );
							}
							$skipped_weeks = array_merge( $skipped_weeks, $archived_support_weeks );
							if ( array() === $import_plan ) {
								if ( array() !== $archived_weeks ) {
									throw new Domain_Error( 'Every new meeting week in this workbook belongs to an archived month.', 409, 'schedule_month_archived' );
								}
								if ( array() !== $archived_support_weeks ) {
									throw new Domain_Error( 'Every new meeting week in this workbook belongs to an archived Support Roster month.', 409, 'support_month_archived' );
								}
								throw new Domain_Error( 'Every meeting week in this workbook already exists.', 409, 'no_new_weeks' );
							}
							$import_fingerprint = self::import_fingerprint( $source['sha256'], $plan, $import_plan );
							if ( self::uploaded_fingerprint_exists( $import_fingerprint, true ) ) {
								throw new Domain_Error( 'These workbook weeks have already been imported.', 409, 'duplicate_import' );
							}

							$now         = Input::now();
							$import_id   = Input::uuid();
							$uploaded_by = get_current_user_id();
							Db::assert_write(
								$wpdb->insert(
									Tables::name( 'uploaded_schedules' ),
									array(
										'id'          => $import_id,
										'filename'    => 'workbook.' . $source['format'],
										'file_sha256' => $import_fingerprint,
										'month'       => $plan[0]['workbookMonth'],
										'year'        => $plan[0]['workbookYear'],
										'uploaded_by' => 0 < $uploaded_by ? $uploaded_by : null,
										'uploaded_at' => $now,
									)
								)
							);

							$week_ids   = array();
							$part_count = 0;
							foreach ( $import_plan as $week ) {
								$week_id = Input::uuid();
								Db::assert_write(
									$wpdb->insert(
										Tables::name( 'meeting_weeks' ),
										array(
											'id'         => $week_id,
											'week_date'  => $week['weekDate'],
											'bible_reading' => $week['bibleReading'],
											'month'      => $week['month'],
											'year'       => $week['year'],
											'created_at' => $now,
											'updated_at' => $now,
										)
									)
								);
								$week_ids[] = $week_id;
								foreach ( $week['parts'] as $part ) {
									Db::assert_write(
										$wpdb->insert(
											Tables::name( 'meeting_parts' ),
											array(
												'id'       => Input::uuid(),
												'meeting_week_id' => $week_id,
												'section'  => $part['section'],
												'part_number' => $part['partNumber'],
												'title'    => $part['title'],
												'duration' => $part['duration'],
												'part_type' => $part['partType'],
												'requires_assistant' => (int) $part['requiresAssistant'],
												'min_rating' => $part['minRating'],
												'song_number' => $part['songNumber'],
												'delegated' => 0,
												'is_placeholder' => (int) $part['isPlaceholder'],
												'study_point' => $part['studyPoint'],
												'created_at' => $now,
												'updated_at' => $now,
											)
										)
									);
									++$part_count;
								}
							}

							$audit = Audit::log(
								'schedule.import',
								'uploaded_schedule',
								$import_id,
								null,
								'success',
								array(
									'bytes'         => $source['bytes'],
									'format'        => $source['format'],
									'weeks'         => count( $import_plan ),
									'weeks_skipped' => count( $skipped_weeks ),
									'record_count'  => $part_count,
									'period'        => $plan[0]['workbookYear'] . '-' . str_pad( (string) $plan[0]['workbookMonth'], 2, '0', STR_PAD_LEFT ),
								)
							);
							if ( false === $audit ) {
								throw new \RuntimeException( 'The required import audit event could not be written.' );
							}

							return array(
								'mode'               => 'commit',
								'importId'           => $import_id,
								'sha256'             => $source['sha256'],
								'format'             => $source['format'],
								'weeksProcessed'     => count( $import_plan ),
								'weeksSkipped'       => count( $skipped_weeks ),
								'skippedWeeks'       => $skipped_weeks,
								'partsProcessed'     => $part_count,
								'weekIds'            => $week_ids,
								'firstImportedMonth' => $import_plan[0]['month'],
								'firstImportedYear'  => $import_plan[0]['year'],
								'workbookMonth'      => $plan[0]['workbookMonth'],
								'workbookYear'       => $plan[0]['workbookYear'],
							);
							}
						)
					),
					static function ( ?\Throwable $error ): never {
						if ( null !== $error ) {
							throw $error;
						}
						throw new Domain_Error( 'Another schedule import is in progress. Try again shortly.', 409, 'import_busy' );
					}
				);
			}
		);
	}

	/**
	 * Build the stored fingerprint for the rows that a commit will insert.
	 *
	 * Complete imports preserve the raw upload SHA for exact-file duplicate
	 * detection. Partial imports deliberately exclude skipped week content,
	 * allowing those weeks to be imported after an archived month is restored.
	 *
	 * @param string                         $source_sha256 Raw upload SHA-256.
	 * @param array<int,array<string,mixed>> $plan          Complete validated plan.
	 * @param array<int,array<string,mixed>> $import_plan   Weeks selected for insertion.
	 *
	 * @return string SHA-256 import fingerprint.
	 * @throws \RuntimeException When the normalized content cannot be encoded.
	 */
	private static function import_fingerprint( string $source_sha256, array $plan, array $import_plan ): string {
		$planned_dates  = array_map(
			static fn( array $week ): string => (string) ( $week['meetingDate'] ?? '' ),
			$plan
		);
		$imported_dates = array_map(
			static fn( array $week ): string => (string) ( $week['meetingDate'] ?? '' ),
			$import_plan
		);
		if ( $planned_dates === $imported_dates ) {
			return $source_sha256;
		}

		$weeks = array_map(
			static function ( array $week ): array {
				// The study point stays out, so that the fingerprints stored
				// before there was one still match the same weeks.
				$parts = array_map(
					static fn( array $part ): array => array(
						'section'           => (string) ( $part['section'] ?? '' ),
						'partNumber'        => (int) ( $part['partNumber'] ?? 0 ),
						'title'             => (string) ( $part['title'] ?? '' ),
						'duration'          => null === ( $part['duration'] ?? null ) ? null : (int) $part['duration'],
						'partType'          => (string) ( $part['partType'] ?? '' ),
						'requiresAssistant' => (bool) ( $part['requiresAssistant'] ?? false ),
						'minRating'         => (int) ( $part['minRating'] ?? 0 ),
						'songNumber'        => null === ( $part['songNumber'] ?? null ) ? null : (int) $part['songNumber'],
						'isPlaceholder'     => (bool) ( $part['isPlaceholder'] ?? false ),
					),
					is_array( $week['parts'] ?? null ) ? $week['parts'] : array()
				);
				return array(
					'meetingDate'  => (string) ( $week['meetingDate'] ?? '' ),
					'weekDate'     => (string) ( $week['weekDate'] ?? '' ),
					'bibleReading' => (string) ( $week['bibleReading'] ?? '' ),
					'month'        => (int) ( $week['month'] ?? 0 ),
					'year'         => (int) ( $week['year'] ?? 0 ),
					'parts'        => $parts,
				);
			},
			$import_plan
		);
		usort(
			$weeks,
			static fn( array $left, array $right ): int => strcmp( $left['meetingDate'], $right['meetingDate'] )
		);
		$encoded = wp_json_encode( $weeks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The normalized import fingerprint could not be encoded.' );
		}
		return hash( 'sha256', "clm-schedule-import-v1\0" . $encoded );
	}

	/**
	 * Separate immutable existing weeks from the rows that may be imported.
	 *
	 * @param array<int,array<string,mixed>> $plan      Validated import plan.
	 * @param list<array<string,mixed>>      $conflicts Existing meeting dates.
	 * @return array{0:list<array<string,mixed>>,1:list<array{weekDate:string,meetingDate:string}>} Import plan and skipped dates.
	 */
	private static function partition_existing_weeks( array $plan, array $conflicts ): array {
		$conflicting_dates = array_fill_keys( array_column( $conflicts, 'meetingDate' ), true );
		$import_plan       = array();
		$skipped_weeks     = array();
		foreach ( $plan as $week ) {
			if ( isset( $conflicting_dates[ $week['meetingDate'] ] ) ) {
				$skipped_weeks[] = array(
					'weekDate'    => (string) $week['weekDate'],
					'meetingDate' => (string) $week['meetingDate'],
				);
				continue;
			}
			$import_plan[] = $week;
		}
		return array( $import_plan, $skipped_weeks );
	}

	/**
	 * Separate meeting weeks whose target month is immutable.
	 *
	 * @param array<int,array<string,mixed>> $plan             Candidate import weeks.
	 * @param array<string,bool>             $archived_periods Archived YYYY-MM keys.
	 * @return array{0:list<array<string,mixed>>,1:list<array{weekDate:string,meetingDate:string,reason:string}>}
	 * @throws Domain_Error When a candidate week cannot be resolved safely.
	 */
	private static function partition_archived_schedule_weeks( array $plan, array $archived_periods ): array {
		$import_plan   = array();
		$skipped_weeks = array();
		foreach ( $plan as $week ) {
			$period = Schedule_Period::for_week( $week );
			if ( null === $period ) {
				throw new Domain_Error( 'A workbook week could not be assigned to a schedule month safely.', 409, 'week_date_unresolved' );
			}
			if ( isset( $archived_periods[ $period['key'] ] ) ) {
				$skipped_weeks[] = array(
					'weekDate'    => (string) ( $week['weekDate'] ?? '' ),
					'meetingDate' => (string) ( $week['meetingDate'] ?? '' ),
					'reason'      => 'archived',
				);
				continue;
			}
			$import_plan[] = $week;
		}
		return array( $import_plan, $skipped_weeks );
	}

	/**
	 * Separate meeting weeks whose Monday-start Support Roster period is
	 * immutable.
	 *
	 * @param array<int,array<string,mixed>> $plan             Candidate import weeks.
	 * @param array<string,bool>             $archived_periods Archived YYYY-MM keys.
	 * @return array{0:list<array<string,mixed>>,1:list<array{weekDate:string,meetingDate:string,reason:string}>}
	 * @throws Domain_Error When a candidate week has no valid meeting period.
	 */
	private static function partition_archived_support_weeks( array $plan, array $archived_periods ): array {
		$import_plan   = array();
		$skipped_weeks = array();
		foreach ( $plan as $week ) {
			$period = Schedule_Period::for_week( $week );
			if ( null === $period ) {
				throw new Domain_Error( 'A workbook week could not be assigned to a Support Roster month safely.', 409, 'week_date_unresolved' );
			}
			if ( isset( $archived_periods[ $period['key'] ] ) ) {
				$skipped_weeks[] = array(
					'weekDate'    => (string) ( $week['weekDate'] ?? '' ),
					'meetingDate' => (string) ( $week['meetingDate'] ?? '' ),
					'reason'      => 'archived',
				);
				continue;
			}
			$import_plan[] = $week;
		}
		return array( $import_plan, $skipped_weeks );
	}
}

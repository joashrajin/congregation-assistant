<?php
/**
 * Encrypted, non-public storage for the files of the notice board and for
 * visiting-speaker media.
 *
 * Every file is validated, encrypted at once with the site data key, and kept
 * only as that authenticated ciphertext. A notice's file is kept in the
 * database, in `private_media_parts`, so the notice board needs no folder: some
 * hosts, WordPress.com among them, show the website no folder outside the
 * public web folder. A notice's file from before schema 1.0.90 may still be in
 * the private folder below, and is read and deleted there.
 *
 * Speaker media arrives inside the invite session's browser AES-GCM envelope,
 * and its ciphertext is written to disk. A private directory must be configured
 * outside every web document root:
 *
 *     define( 'CLM_PRIVATE_MEDIA_PATH', '/srv/clm-private-media' );
 *
 * The configured directory must already exist, be owned by the PHP process
 * user, and have mode 0700 on a POSIX filesystem.
 *
 * Speaker uploads remain disabled unless that location, HTTPS, the encryption
 * keys, Fileinfo, and a sufficiently large PHP request limit are all available.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/** Manage encrypted files that are never public. */
final class Private_Media {
	public const MAX_BYTES                    = 8 * MB_IN_BYTES;
	public const OWNER_TYPE                   = 'public_talk';
	public const OWNER_TYPE_ANNOUNCEMENT      = 'announcement';
	public const OWNER_TYPE_MAINTENANCE_CARD  = 'maintenance_card';
	public const MAX_ANNOUNCEMENT_ATTACHMENTS = 3;
	public const MAINTENANCE_MAX_BYTES        = 4 * MB_IN_BYTES;
	/** A file of a notice that waits for approval, or was not approved; see Domain\Notice_Proposals. */
	public const OWNER_TYPE_NOTICE_PROPOSAL = 'announcement_proposal';
	/**
	 * All files of one notice together. A new notice carries its files in one
	 * request as base64 (4/3 of their size), and the routes accept 15 MB.
	 */
	public const MAX_LIVE_BYTES_PER_ANNOUNCEMENT = 11 * MB_IN_BYTES;
	/** The apps refuse a whole list for one longer file name; counted as they count it, in UTF-16 units. */
	public const MAX_ANNOUNCEMENT_FILE_NAME = 200;

	private const MIN_REQUEST_BYTES          = 16 * MB_IN_BYTES;
	private const MIN_AVAILABLE_MEMORY_BYTES = 192 * MB_IN_BYTES;
	/** What encrypting the largest file still needs once the request with it is in memory. */
	private const MIN_STORE_MEMORY_BYTES      = 64 * MB_IN_BYTES;
	private const MAX_CIPHERTEXT_FILE_BYTES   = 16 * MB_IN_BYTES;
	private const MAX_LIVE_ROWS_PER_TALK      = 2;
	private const MAX_LIVE_BYTES_PER_TALK     = 16 * MB_IN_BYTES;
	private const MAX_LIVE_SITE_ROWS          = 1000;
	private const MAX_LIVE_SITE_BYTES         = 512 * MB_IN_BYTES;
	private const MAX_LIVE_ANNOUNCEMENT_ROWS  = 150;
	private const MAX_LIVE_ANNOUNCEMENT_BYTES = 256 * MB_IN_BYTES;
	private const MAX_LIVE_MAINTENANCE_ROWS   = 100;
	private const MAX_LIVE_MAINTENANCE_BYTES  = 128 * MB_IN_BYTES;
	private const PENDING_TTL                 = DAY_IN_SECONDS;
	private const CLEANUP_LIMIT               = 100;
	private const FILESYSTEM_SCAN_LIMIT       = 2000;
	private const MAX_PURGE_ENTRIES           = 10000;
	/** The part of MAX_LIVE_ANNOUNCEMENT_* that notices for approval may take, so that they never fill the notice board. */
	private const MAX_LIVE_PROPOSAL_ROWS  = 60;
	private const MAX_LIVE_PROPOSAL_BYTES = 96 * MB_IN_BYTES;
	/** Ciphertext in one row of `private_media_parts`, far below any host's max_allowed_packet. */
	private const PART_BYTES = 512 * 1024;
	/** `storage_ref_encrypted` of a file whose ciphertext is in `private_media_parts` and not in the private folder. */
	private const IN_DATABASE = '';

	/**
	 * Canonical MIME type => accepted filename extensions and Fileinfo aliases.
	 *
	 * Deliberately excludes SVG, HTML, XML, PDF, office documents, archives,
	 * executable formats, and scripts. Downloads are attachments with nosniff.
	 */
	private const ALLOWED_TYPES = array(
		'image/jpeg'      => array(
			'extensions' => array( 'jpg', 'jpeg' ),
			'detected'   => array( 'image/jpeg' ),
		),
		'image/png'       => array(
			'extensions' => array( 'png' ),
			'detected'   => array( 'image/png' ),
		),
		'image/webp'      => array(
			'extensions' => array( 'webp' ),
			'detected'   => array( 'image/webp' ),
		),
		'image/gif'       => array(
			'extensions' => array( 'gif' ),
			'detected'   => array( 'image/gif' ),
		),
		'audio/mpeg'      => array(
			'extensions' => array( 'mp3' ),
			'detected'   => array( 'audio/mpeg', 'audio/mp3' ),
		),
		'audio/mp4'       => array(
			'extensions' => array( 'm4a' ),
			'detected'   => array( 'audio/mp4', 'video/mp4' ),
		),
		'audio/ogg'       => array(
			'extensions' => array( 'ogg', 'oga' ),
			'detected'   => array( 'audio/ogg', 'application/ogg' ),
		),
		'audio/wav'       => array(
			'extensions' => array( 'wav' ),
			'detected'   => array( 'audio/wav', 'audio/x-wav', 'audio/vnd.wave' ),
		),
		'video/mp4'       => array(
			'extensions' => array( 'mp4', 'm4v' ),
			'detected'   => array( 'video/mp4' ),
		),
		'video/webm'      => array(
			'extensions' => array( 'webm' ),
			'detected'   => array( 'video/webm', 'audio/webm' ),
		),
		'video/quicktime' => array(
			'extensions' => array( 'mov' ),
			'detected'   => array( 'video/quicktime' ),
		),
		'video/ogg'       => array(
			'extensions' => array( 'ogv' ),
			'detected'   => array( 'video/ogg', 'application/ogg' ),
		),
	);

	/**
	 * Canonical MIME types allowed for Notice Board notice attachments.
	 *
	 * Kept separate from ALLOWED_TYPES so public_talk media allowlists remain
	 * unchanged. Each entry is additionally verified with magic-byte checks.
	 */
	private const ANNOUNCEMENT_ALLOWED_TYPES = array(
		'application/pdf' => array(
			'extensions' => array( 'pdf' ),
			'detected'   => array( 'application/pdf', 'application/x-pdf' ),
		),
		'image/jpeg'      => array(
			'extensions' => array( 'jpg', 'jpeg' ),
			'detected'   => array( 'image/jpeg' ),
		),
		'image/png'       => array(
			'extensions' => array( 'png' ),
			'detected'   => array( 'image/png' ),
		),
		'image/webp'      => array(
			'extensions' => array( 'webp' ),
			'detected'   => array( 'image/webp' ),
		),
	);

	/**
	 * Tombstoned media whose ciphertext is deleted after SQL commit.
	 *
	 * @var list<array{id:string,owner_type:string,group_id:?int,storage_ref_encrypted:string,status:string}>
	 */
	private static array $delete_after_commit = array();

	/**
	 * Newly created files removed if the SQL transaction rolls back.
	 *
	 * @var list<string>
	 */
	private static array $delete_after_rollback = array();

	/**
	 * Whether this worker holds the cross-talk storage mutex.
	 *
	 * @var bool
	 */
	private static bool $quota_lock_held = false;

	/**
	 * Exact advisory-lock name held by this request.
	 *
	 * @var string|null
	 */
	private static ?string $quota_lock_name = null;

	/**
	 * Whether this request has stored a notice file.
	 *
	 * @var bool
	 */
	private static bool $announcement_file_stored = false;

	/** Register authenticated download and retention-cleanup hooks. */
	public static function register(): void {
		add_action( 'admin_post_clm_private_media_download', array( self::class, 'handle_download' ) );
		add_action( 'admin_post_clm_announcement_attachment_download', array( self::class, 'handle_announcement_download' ) );
		add_action( 'admin_post_clm_notice_proposal_attachment_download', array( self::class, 'handle_proposal_download' ) );
		// WordPress pads argument-less do_action() calls with an empty string.
		// Explicitly accept zero hook arguments so cleanup_orphans() receives its
		// validated default limit rather than a non-numeric compatibility value.
		add_action( 'clm_overseer_private_media_cleanup', array( self::class, 'cleanup_orphans' ), 10, 0 );
	}

	/**
	 * Run an uninstall-critical operation under the same mutex as uploads and
	 * retention cleanup.
	 *
	 * Installer::purge_site() must wrap both purge_for_uninstall() and every
	 * plugin-table DROP in one call so an upload cannot create ciphertext after
	 * the directory preflight but before its metadata table is removed. The
	 * callback form makes release on exceptions mandatory. Re-entry is rejected
	 * because releasing a lock owned by an outer storage operation would make the
	 * remaining work raceable.
	 *
	 * @template T
	 * @param callable():T $operation Operation executed while the mutex is held.
	 * @return T
	 * @throws RuntimeException When a nested operation tries to reacquire the lock.
	 */
	public static function with_site_storage_lock( callable $operation ): mixed {
		if ( self::$quota_lock_held ) {
			throw new RuntimeException( 'media-storage-lock-reentrant' );
		}

		self::acquire_quota_lock();
		try {
			return $operation();
		} finally {
			self::release_quota_lock();
		}
	}

	/**
	 * Minimum configuration disclosed to a public talk form.
	 *
	 * @return array{enabled:bool,message:string,uploadUrl?:string,maxBytes?:int,acceptedTypes?:list<string>}
	 * @throws RuntimeException Internally when HTTPS is unavailable; converted to disabled state.
	 * @throws RuntimeException Internally when the data key is unavailable; converted to disabled state.
	 * @throws RuntimeException Internally when Fileinfo is unavailable; converted to disabled state.
	 * @throws RuntimeException Internally when request limits are unsafe; converted to disabled state.
	 * @throws RuntimeException Internally when memory limits are unsafe; converted to disabled state.
	 */
	public static function public_configuration(): array {
		try {
			if ( ! Security_Hardening::request_is_https() ) {
				throw new RuntimeException( 'https-required' );
			}
			if ( ! Crypto::is_configured() ) {
				throw new RuntimeException( 'data-key-required' );
			}
			Crypto::token_key_material();
			if ( ! class_exists( 'finfo' ) ) {
				throw new RuntimeException( 'fileinfo-required' );
			}
			if ( self::php_post_limit() < self::MIN_REQUEST_BYTES ) {
				throw new RuntimeException( 'request-limit-too-small' );
			}
			if ( self::php_available_memory() < self::MIN_AVAILABLE_MEMORY_BYTES ) {
				throw new RuntimeException( 'memory-limit-too-small' );
			}
			self::storage_root( true );

			return array(
				'enabled'       => true,
				'message'       => __( 'You may attach one image, audio, or video file. It is encrypted before transfer and stored only as encrypted data.', 'clm-overseer-suite' ),
				'uploadUrl'     => rest_url( 'clm/v1/public/talk-media' ),
				'maxBytes'      => self::MAX_BYTES,
				'acceptedTypes' => array_keys( self::ALLOWED_TYPES ),
			);
		} catch ( Throwable ) {
			return array(
				'enabled' => false,
				'message' => __( 'Private encrypted file upload is unavailable. Describe any media in the notes and contact the coordinator separately.', 'clm-overseer-suite' ),
			);
		}
	}

	/**
	 * Configuration and fail-closed status for Notice Board attachments.
	 *
	 * @return array{enabled:bool,message:string,maxBytes:int,maxTotalBytes:int,maxAttachments:int,acceptedTypes:list<string>}
	 * @throws RuntimeException Internally when prerequisites fail; converted to disabled state.
	 */
	public static function announcement_configuration(): array {
		try {
			self::assert_announcement_storage();
			if ( self::php_post_limit() < self::MIN_REQUEST_BYTES ) {
				throw new RuntimeException( 'request-limit-too-small' );
			}
			if ( ! self::has_memory_for_announcement_files() ) {
				throw new RuntimeException( 'memory-limit-too-small' );
			}

			return array(
				'enabled'        => true,
				'message'        => __( 'Add up to 3 PDF, JPEG, PNG or WebP files, up to 8 MB each and 11 MB together. They are stored encrypted.', 'clm-overseer-suite' ),
				'maxBytes'       => self::MAX_BYTES,
				'maxTotalBytes'  => self::MAX_LIVE_BYTES_PER_ANNOUNCEMENT,
				'maxAttachments' => self::MAX_ANNOUNCEMENT_ATTACHMENTS,
				'acceptedTypes'  => array_keys( self::ANNOUNCEMENT_ALLOWED_TYPES ),
			);
		} catch ( Throwable $error ) {
			return array(
				'enabled'        => false,
				'message'        => self::announcement_setup_message( $error->getMessage() ),
				'maxBytes'       => self::MAX_BYTES,
				'maxTotalBytes'  => self::MAX_LIVE_BYTES_PER_ANNOUNCEMENT,
				'maxAttachments' => self::MAX_ANNOUNCEMENT_ATTACHMENTS,
				'acceptedTypes'  => array_keys( self::ANNOUNCEMENT_ALLOWED_TYPES ),
			);
		}
	}

	/**
	 * What the site still needs before notices can have files.
	 *
	 * @param string $reason Code from announcement_configuration() or assert_announcement_storage().
	 */
	private static function announcement_setup_message( string $reason ): string {
		$need = match ( $reason ) {
			'https-required'          => __( 'Files can’t be added until the site uses HTTPS.', 'clm-overseer-suite' ),
			'fileinfo-required'       => __( 'Files can’t be added until the web host switches on PHP’s fileinfo extension.', 'clm-overseer-suite' ),
			'request-limit-too-small' => __( 'Files can’t be added until the web host sets PHP’s post_max_size to 16 MB or more.', 'clm-overseer-suite' ),
			'memory-limit-too-small'  => __( 'Files can’t be added until the web host gives PHP more memory (memory_limit of 256 MB or more).', 'clm-overseer-suite' ),
			default                   => __( 'Files can’t be added until the site’s encryption keys are set up.', 'clm-overseer-suite' ),
		};
		return $need . ' ' . __( 'Notices without files work normally.', 'clm-overseer-suite' );
	}

	/**
	 * Whether a request with the largest files fits in PHP's memory.
	 *
	 * The answer to an upload still holds that upload, so what is free then says
	 * nothing about the next one: a file that was stored is the proof.
	 */
	private static function has_memory_for_announcement_files(): bool {
		return self::$announcement_file_stored || self::php_available_memory() >= self::MIN_AVAILABLE_MEMORY_BYTES;
	}

	/**
	 * What a notice file cannot be stored without, however small it is.
	 *
	 * @throws RuntimeException When HTTPS, a key or fileinfo is missing.
	 */
	private static function assert_announcement_storage(): void {
		if ( ! Security_Hardening::request_is_https() ) {
			throw new RuntimeException( 'https-required' );
		}
		if ( ! Crypto::is_configured() ) {
			throw new RuntimeException( 'data-key-required' );
		}
		Crypto::token_key_material();
		if ( ! class_exists( 'finfo' ) ) {
			throw new RuntimeException( 'fileinfo-required' );
		}
	}

	/**
	 * Validate and store one encrypted notice file inside the caller's SQL transaction.
	 *
	 * Domain\Announcements::with_files() is the caller: it holds the storage
	 * lock around the transaction that also writes the notice. The ciphertext is
	 * in the same database, so it is saved or rolled back with the notice.
	 *
	 * @param string $announcement_id Owning announcement identifier.
	 * @param int    $created_by      WordPress user ID uploading the file.
	 * @param string $file_name       Original submitted filename.
	 * @param string $declared_mime   Declared MIME type.
	 * @param string $bytes           Raw file bytes.
	 * @param string $owner_type      OWNER_TYPE_NOTICE_PROPOSAL when the notice waits for approval.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int}
	 * @throws RuntimeException When private storage is unconfigured, validation fails, or quotas are exceeded.
	 */
	public static function store_announcement_attachment_in_transaction(
		string $announcement_id,
		int $created_by,
		string $file_name,
		string $declared_mime,
		string $bytes,
		string $owner_type = self::OWNER_TYPE_ANNOUNCEMENT
	): array {
		global $wpdb;

		self::assert_id( $announcement_id );
		if ( ! self::$quota_lock_held ) {
			throw new RuntimeException( 'media-storage-lock-required' );
		}
		try {
			self::assert_announcement_storage();
		} catch ( Throwable ) {
			throw new RuntimeException( 'announcement-media-unavailable' );
		}
		// The request is in memory by now, so this asks for less than announcement_configuration() does before one.
		if ( self::php_available_memory() < self::MIN_STORE_MEMORY_BYTES ) {
			throw new RuntimeException( 'media-memory-insufficient' );
		}
		$byte_size = strlen( $bytes );
		if ( $byte_size < 1 || $byte_size > self::MAX_BYTES ) {
			throw new RuntimeException( 'media-size-invalid' );
		}

		$file       = self::validate_announcement_file( $file_name, $declared_mime, $bytes );
		$sha256     = self::content_fingerprint( $bytes );
		$shown_size = Picture_Metadata::shown_size( $file['mime'], $bytes );
		$table      = Installer::table( 'private_media' );
		try {
			self::assert_room_on_notice( $owner_type, $announcement_id, $byte_size );
			if ( self::OWNER_TYPE_NOTICE_PROPOSAL === $owner_type ) {
				[ $rows, $bytes_used ] = self::live_notice_files( $owner_type, $owner_type );
				if ( $rows + 1 > self::MAX_LIVE_PROPOSAL_ROWS || $bytes_used + $byte_size > self::MAX_LIVE_PROPOSAL_BYTES ) {
					throw new RuntimeException( 'proposal-quota-exceeded' );
				}
			}
			[ $rows, $bytes_used ] = self::live_notice_files( self::OWNER_TYPE_ANNOUNCEMENT, self::OWNER_TYPE_NOTICE_PROPOSAL );
			if ( $rows + 1 > self::MAX_LIVE_ANNOUNCEMENT_ROWS || $bytes_used + $byte_size > self::MAX_LIVE_ANNOUNCEMENT_BYTES ) {
				// Who sends one for approval cannot remove a file from the board.
				throw new RuntimeException( self::OWNER_TYPE_NOTICE_PROPOSAL === $owner_type ? 'proposal-quota-exceeded' : 'media-quota-exceeded' );
			}

			$id = wp_generate_uuid4();
			self::assert_id( $id );
			$content_envelope = Crypto::encrypt( $bytes, 'announcement_media.content', $id, null );
			self::forget( $bytes );
			if ( strlen( $content_envelope ) > self::MAX_CIPHERTEXT_FILE_BYTES ) {
				throw new RuntimeException( 'media-ciphertext-too-large' );
			}

			$now           = current_time( 'mysql', true );
			$metadata_json = wp_json_encode(
				array(
					'fileName'   => $file['name'],
					'mimeType'   => $file['mime'],
					'byteSize'   => $byte_size,
					'uploadedAt' => gmdate( DATE_ATOM ),
				) + $shown_size,
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			if ( ! is_string( $metadata_json ) ) {
				throw new RuntimeException( 'media-metadata-invalid' );
			}

			$inserted = $wpdb->insert(
				$table,
				array(
					'id'                    => $id,
					'group_id'              => null,
					'owner_type'            => $owner_type,
					'owner_id'              => $announcement_id,
					'storage_ref_encrypted' => self::IN_DATABASE,
					'metadata_encrypted'    => Crypto::encrypt( $metadata_json, 'announcement_media.metadata', $id, null ),
					'encryption_key_id'     => Crypto::key_id(),
					'content_encrypted'     => 1,
					'content_key_id'        => Crypto::key_id(),
					'mime_type'             => $file['mime'],
					'byte_size'             => $byte_size,
					'sha256'                => $sha256,
					'status'                => 'active',
					'created_by'            => $created_by > 0 ? $created_by : null,
					'created_at'            => $now,
					'updated_at'            => $now,
					'deleted_at'            => null,
				)
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'media-write-failed' );
			}
			// After its row, so that a connection lost between the pieces takes the row with it.
			self::write_parts( $id, $content_envelope );
			self::assert_stored( $id, strlen( $content_envelope ), $owner_type );
			self::forget( $content_envelope );
			self::audit( 'private_media.announcement_upload', $id, null, 'success' );
			self::$announcement_file_stored = true;

			return array(
				'id'       => $id,
				'fileName' => $file['name'],
				'mimeType' => $file['mime'],
				'byteSize' => $byte_size,
			);
		} finally {
			self::forget( $bytes );
		}
	}

	/**
	 * Refuse one more file when the notice has enough of them, inside the caller's transaction.
	 *
	 * @param string $owner_type OWNER_TYPE_ANNOUNCEMENT or OWNER_TYPE_NOTICE_PROPOSAL.
	 * @param string $owner_id   Notice identifier.
	 * @param int    $byte_size  Size of the file to add.
	 * @throws RuntimeException When there is no room, or nobody can tell.
	 */
	private static function assert_room_on_notice( string $owner_type, string $owner_id, int $byte_size ): void {
		global $wpdb;

		Db::clear_error();
		$existing = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,byte_size FROM %i WHERE owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL FOR UPDATE",
				Installer::table( 'private_media' ),
				$owner_type,
				$owner_id
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) || Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$notice_bytes = 0;
		foreach ( $existing as $row ) {
			$row_bytes = self::nonnegative_database_integer( $row['byte_size'] ?? null );
			if ( null === $row_bytes ) {
				throw new RuntimeException( 'media-lock-row-invalid' );
			}
			$notice_bytes += $row_bytes;
		}
		if ( count( $existing ) + 1 > self::MAX_ANNOUNCEMENT_ATTACHMENTS ) {
			throw new RuntimeException( 'notice-files-too-many' );
		}
		if ( $notice_bytes + $byte_size > self::MAX_LIVE_BYTES_PER_ANNOUNCEMENT ) {
			throw new RuntimeException( 'notice-files-too-large' );
		}
	}

	/**
	 * How many files the notices of these two kinds have, and their size.
	 *
	 * @param string $one     Owner type.
	 * @param string $another Another, or the same.
	 * @return array{0:int,1:int} Files and bytes.
	 * @throws RuntimeException When they cannot be counted.
	 */
	private static function live_notice_files( string $one, string $another ): array {
		global $wpdb;

		Db::clear_error();
		$usage = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS live_rows, COALESCE(SUM(byte_size), 0) AS live_bytes FROM %i WHERE owner_type IN (%s,%s) AND deleted_at IS NULL AND status IN ('active','pending')",
				Installer::table( 'private_media' ),
				$one,
				$another
			),
			ARRAY_A
		);
		if ( ! is_array( $usage ) || Db::has_error() ) {
			throw new RuntimeException( 'media-quota-unavailable' );
		}
		$rows  = self::nonnegative_database_integer( $usage['live_rows'] ?? null );
		$bytes = self::nonnegative_database_integer( $usage['live_bytes'] ?? null );
		if ( null === $rows || null === $bytes ) {
			throw new RuntimeException( 'media-quota-unavailable' );
		}
		return array( $rows, $bytes );
	}

	/**
	 * Give the files of a notice that was approved to the notice it became,
	 * inside the caller's transaction. Nothing is read or encrypted again.
	 *
	 * @param string $proposal_id     What waited for approval.
	 * @param string $announcement_id The notice it became.
	 * @throws RuntimeException When they cannot be given to it.
	 */
	public static function move_proposal_files_in_transaction( string $proposal_id, string $announcement_id ): void {
		self::hand_over( $proposal_id, null, self::OWNER_TYPE_ANNOUNCEMENT, $announcement_id );
		if ( ! self::proposal_has_files( $proposal_id, array() ) ) {
			throw new RuntimeException( 'media-write-failed' );
		}
	}

	/**
	 * Give files back to the notice that was not approved, when the one that
	 * was sent in its place is taken back: only the first is listed then.
	 *
	 * @param string $from   What was taken back.
	 * @param string $to     The one that was not approved.
	 * @param string $before When that was: a file from after it was never part of it.
	 * @throws RuntimeException When they cannot be given back.
	 */
	public static function return_proposal_files_in_transaction( string $from, string $to, string $before ): void {
		self::hand_over( $from, null, self::OWNER_TYPE_NOTICE_PROPOSAL, $to, $before );
	}

	/**
	 * Take a file along to a notice that is sent for approval again, inside the
	 * caller's transaction and under the storage lock, as an upload is.
	 *
	 * @param string $media_id Private-media identifier.
	 * @param string $from     The earlier one it was sent with; the caller checked whose that is.
	 * @param string $to       The new one.
	 * @throws RuntimeException When the file is no longer there, or the new one has no room for it.
	 */
	public static function take_proposal_file_in_transaction( string $media_id, string $from, string $to ): void {
		global $wpdb;

		self::assert_id( $media_id );
		if ( ! self::$quota_lock_held ) {
			throw new RuntimeException( 'media-storage-lock-required' );
		}
		Db::clear_error();
		$size = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT byte_size FROM %i WHERE id = %s AND owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL FOR UPDATE",
				Installer::table( 'private_media' ),
				$media_id,
				self::OWNER_TYPE_NOTICE_PROPOSAL,
				$from
			)
		);
		if ( Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$bytes = self::nonnegative_database_integer( $size );
		if ( null === $bytes ) {
			throw new RuntimeException( 'media-unavailable' );
		}
		self::assert_room_on_notice( self::OWNER_TYPE_NOTICE_PROPOSAL, $to, $bytes );
		if ( 1 !== self::hand_over( $from, $media_id, self::OWNER_TYPE_NOTICE_PROPOSAL, $to ) ) {
			throw new RuntimeException( 'media-unavailable' );
		}
	}

	/**
	 * Change whose files these are. What encrypts them names the file and not its notice.
	 *
	 * It asks for the new owner in the same statement: when the database drops the connection,
	 * WordPress repeats only the statement that failed, and what was written before it is gone.
	 *
	 * @param string      $from     The notice for approval they belong to.
	 * @param string|null $media_id One of them, or null for all.
	 * @param string      $type     Owner type from now on.
	 * @param string      $to       Owner from now on.
	 * @param string      $before   Only those that were added by then.
	 * @return int How many files.
	 * @throws RuntimeException When it cannot be saved.
	 */
	private static function hand_over( string $from, ?string $media_id, string $type, string $to, string $before = '9999-12-31 23:59:59' ): int {
		global $wpdb;

		self::assert_id( $from );
		self::assert_id( $to );
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET owner_type = %s, owner_id = %s, updated_at = %s WHERE owner_type = %s AND owner_id = %s AND status = 'active' AND created_at <= %s AND (id = %s OR %s = '') AND %s IN (SELECT id FROM %i)",
				Installer::table( 'private_media' ),
				$type,
				$to,
				current_time( 'mysql', true ),
				self::OWNER_TYPE_NOTICE_PROPOSAL,
				$from,
				$before,
				(string) $media_id,
				(string) $media_id,
				$to,
				self::notice_table( $type )
			)
		);
		if ( false === $moved ) {
			throw new RuntimeException( 'media-write-failed' );
		}
		return (int) $moved;
	}

	/**
	 * The table with the notices that files of this kind belong to.
	 *
	 * @param string $owner_type OWNER_TYPE_ANNOUNCEMENT or OWNER_TYPE_NOTICE_PROPOSAL.
	 */
	private static function notice_table( string $owner_type ): string {
		return Installer::table( self::OWNER_TYPE_ANNOUNCEMENT === $owner_type ? 'announcements' : 'announcement_proposals' );
	}

	/**
	 * The earlier notice for approval that a file was sent with.
	 *
	 * @param string $media_id Private-media identifier.
	 * @return string|null Null when it is not there, or on the notice board.
	 * @throws RuntimeException When it cannot be read.
	 */
	public static function proposal_of_file( string $media_id ): ?string {
		global $wpdb;

		Db::clear_error();
		$owner = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM %i WHERE id = %s AND owner_type = %s AND status = 'active' AND deleted_at IS NULL",
				Installer::table( 'private_media' ),
				$media_id,
				self::OWNER_TYPE_NOTICE_PROPOSAL
			)
		);
		if ( Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		return is_string( $owner ) ? $owner : null;
	}

	/**
	 * Whether a notice for approval has exactly these files, so that one sent
	 * twice, because the first answer was lost, is known again.
	 *
	 * @param string                  $proposal_id What waits for approval.
	 * @param array<int,array<mixed>> $files       Each with the `id` of a file taken along, or its `bytes`.
	 * @param string                  $owner_type  OWNER_TYPE_ANNOUNCEMENT for the notice that it became.
	 * @phpstan-param list<array{id?:string,bytes?:string,...}> $files
	 * @throws RuntimeException When its files cannot be read.
	 */
	public static function proposal_has_files( string $proposal_id, array $files, string $owner_type = self::OWNER_TYPE_NOTICE_PROPOSAL ): bool {
		global $wpdb;

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,sha256 FROM %i WHERE owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL",
				Installer::table( 'private_media' ),
				$owner_type,
				$proposal_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$stored = array_column( $rows, 'sha256', 'id' );
		foreach ( $files as $file ) {
			$id = $file['id'] ?? array_search( self::content_fingerprint( (string) ( $file['bytes'] ?? '' ) ), $stored, true );
			if ( ! is_string( $id ) || ! isset( $stored[ $id ] ) ) {
				return false;
			}
			unset( $stored[ $id ] );
		}
		return array() === $stored;
	}

	/**
	 * Notices that are not there, by the files that are left of them: a lost
	 * connection can save a file without its notice.
	 *
	 * @param string $owner_type OWNER_TYPE_ANNOUNCEMENT or OWNER_TYPE_NOTICE_PROPOSAL.
	 * @return list<string> Identifiers that are not known, 500 at most.
	 * @throws RuntimeException When they cannot be read.
	 */
	public static function unknown_notices_with_files( string $owner_type ): array {
		global $wpdb;

		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL AND owner_id NOT IN (SELECT id FROM %i) LIMIT 500',
				Installer::table( 'private_media' ),
				$owner_type,
				self::notice_table( $owner_type )
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new RuntimeException( 'media-cleanup-query-failed' );
		}
		return array_map( 'strval', array_values( $ids ) );
	}

	/**
	 * Delete the files of notices that were sent for approval, inside the
	 * caller's transaction. They are always in the database and never in the
	 * private folder, so nothing is left to do after it.
	 *
	 * @param string[] $proposal_ids What waited for approval.
	 * @throws RuntimeException When they cannot be deleted.
	 */
	public static function delete_proposal_files_in_transaction( array $proposal_ids ): void {
		global $wpdb;

		if ( array() === $proposal_ids ) {
			return;
		}
		$media        = Installer::table( 'private_media' );
		$placeholders = implode( ',', array_fill( 0, count( $proposal_ids ), '%s' ) );
		$owners       = array( $media, self::OWNER_TYPE_NOTICE_PROPOSAL, ...array_values( $proposal_ids ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s per identifier.
		$parts = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE media_id IN (SELECT id FROM %i WHERE owner_type = %s AND owner_id IN ($placeholders))", Installer::table( 'private_media_parts' ), ...$owners ) );
		$rows  = false === $parts ? false : $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE owner_type = %s AND owner_id IN ($placeholders)", ...$owners ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( false === $rows ) {
			throw new RuntimeException( 'media-delete-failed' );
		}
	}

	/**
	 * List active attachments for a set of announcement identifiers, in the
	 * order in which they were added. Those added together stand by name, so
	 * that the pages of a letter follow each other.
	 *
	 * @param array<int,string> $announcement_ids Announcement identifiers.
	 * @param string            $owner_type       OWNER_TYPE_NOTICE_PROPOSAL for notices that wait for approval.
	 * @return array<string,list<array{id:string,fileName:string,mimeType:string,byteSize:int,width?:int,height?:int}>> A picture
	 *     has its width and height, so that the apps can set the room for it aside; one that was added before they were kept has none.
	 */
	public static function list_announcement_attachments( array $announcement_ids, string $owner_type = self::OWNER_TYPE_ANNOUNCEMENT ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( $announcement_ids, static fn( mixed $id ): bool => is_string( $id ) && '' !== $id ) ) );
		if ( array() === $ids || ! Crypto::is_configured() ) {
			return array();
		}
		$table        = Installer::table( 'private_media' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args         = array_merge( array( $table, $owner_type ), $ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated announcement IDs.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,owner_id,owner_type,group_id,metadata_encrypted,mime_type,byte_size,created_at FROM %i WHERE owner_type = %s AND owner_id IN ($placeholders) AND status = 'active' AND deleted_at IS NULL ORDER BY id",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			return array();
		}
		$grouped = array();
		foreach ( $rows as $row ) {
			try {
				$metadata = self::decrypt_metadata( $row );
				$owner_id = (string) ( $row['owner_id'] ?? '' );
				if ( '' === $owner_id ) {
					continue;
				}
				$grouped[ $owner_id ][] = array(
					'id'       => (string) $row['id'],
					'fileName' => self::announcement_file_name( (string) ( $metadata['fileName'] ?? '' ), (string) $row['mime_type'] ),
					'mimeType' => (string) $row['mime_type'],
					'byteSize' => (int) $row['byte_size'],
				) + array_filter( array_intersect_key( $metadata, array_flip( array( 'width', 'height' ) ) ), 'is_int' );
			} catch ( Throwable ) {
				continue;
			}
		}
		$added = array_column( $rows, 'created_at', 'id' );
		foreach ( $grouped as &$files ) {
			// Equal ones keep their order in the second sort.
			usort( $files, static fn ( array $a, array $b ): int => strnatcasecmp( $a['fileName'], $b['fileName'] ) );
			usort( $files, static fn ( array $a, array $b ): int => strcmp( (string) $added[ $a['id'] ], (string) $added[ $b['id'] ] ) );
		}
		return $grouped;
	}

	/**
	 * Identifiers of the active files of these notices, for the board's version.
	 * Unlike list_announcement_attachments() it decrypts nothing: any phone may
	 * ask for the version, unsigned.
	 *
	 * @param array<int,string> $announcement_ids Announcement identifiers.
	 * @return list<string>
	 * @throws RuntimeException When they cannot be read.
	 */
	public static function announcement_attachment_ids( array $announcement_ids ): array {
		global $wpdb;

		if ( array() === $announcement_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $announcement_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of announcement IDs.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE owner_type = %s AND owner_id IN ($placeholders) AND status = 'active' AND deleted_at IS NULL ORDER BY id",
				...array_merge( array( Installer::table( 'private_media' ), self::OWNER_TYPE_ANNOUNCEMENT ), $announcement_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		return array_map( 'strval', array_values( $ids ) );
	}

	/**
	 * Identifiers of the active files that somebody else than this account
	 * added to a notice.
	 *
	 * @param string $announcement_id Announcement identifier.
	 * @param int    $user_id         WordPress user ID.
	 * @return list<string>
	 * @throws RuntimeException When they cannot be read.
	 */
	public static function announcement_attachment_ids_by_others( string $announcement_id, int $user_id ): array {
		global $wpdb;

		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL AND (created_by IS NULL OR created_by <> %d) ORDER BY id",
				Installer::table( 'private_media' ),
				self::OWNER_TYPE_ANNOUNCEMENT,
				$announcement_id,
				$user_id
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		return array_map( 'strval', array_values( $ids ) );
	}

	/**
	 * Read and decrypt one active attachment belonging to an announcement.
	 *
	 * Caller MUST verify authentication and notice audience eligibility first.
	 *
	 * @param string $announcement_id Owning announcement identifier.
	 * @param string $media_id        Private-media identifier.
	 * @param string $owner_type      OWNER_TYPE_NOTICE_PROPOSAL when it waits for approval.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string}
	 * @throws RuntimeException When the attachment is unavailable or integrity verification fails.
	 */
	public static function read_announcement_attachment( string $announcement_id, string $media_id, string $owner_type = self::OWNER_TYPE_ANNOUNCEMENT ): array {
		global $wpdb;

		self::assert_id( $announcement_id );
		self::assert_id( $media_id );
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %s AND owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL LIMIT 1",
				$table,
				$media_id,
				$owner_type,
				$announcement_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || Db::has_error() ) {
			throw new RuntimeException( 'media-unavailable' );
		}
		$id         = (string) $row['id'];
		$metadata   = self::decrypt_metadata( $row );
		$ciphertext = self::is_in_database( $row )
			? self::read_parts( $id )
			: self::read_file_in_folder( Crypto::decrypt( (string) $row['storage_ref_encrypted'], 'announcement_media.storage_ref', $id, null ) );
		$plaintext  = Crypto::decrypt( $ciphertext, 'announcement_media.content', $id, null );
		self::forget( $ciphertext );
		if ( strlen( $plaintext ) !== (int) $row['byte_size'] || strlen( $plaintext ) > self::MAX_BYTES || ! hash_equals( (string) $row['sha256'], self::content_fingerprint( $plaintext ) ) ) {
			self::forget( $plaintext );
			throw new RuntimeException( 'media-integrity-failed' );
		}
		$file_name = self::announcement_file_name( (string) ( $metadata['fileName'] ?? '' ), (string) $row['mime_type'] );
		// An open notice reads its pictures by itself, each time an app starts.
		Audit::log_daily( 'private_media.announcement_download', 'private_media', $id );

		return array(
			'id'       => $id,
			'fileName' => $file_name,
			'mimeType' => (string) $row['mime_type'],
			'byteSize' => (int) $row['byte_size'],
			'bytes'    => $plaintext,
		);
	}

	/**
	 * Whether a file's ciphertext is in the database and not in the private folder.
	 *
	 * @param array<string,mixed> $row Private-media database row.
	 */
	private static function is_in_database( array $row ): bool {
		return self::IN_DATABASE === ( $row['storage_ref_encrypted'] ?? null );
	}

	/**
	 * Write a file's ciphertext to the database, inside the caller's transaction.
	 *
	 * @param string $id         Private-media identifier.
	 * @param string $ciphertext Authenticated encryption envelope, which is ASCII.
	 * @throws RuntimeException When a part cannot be written.
	 */
	private static function write_parts( string $id, string $ciphertext ): void {
		global $wpdb;

		$table  = Installer::table( 'private_media_parts' );
		$length = strlen( $ciphertext );
		for ( $part = 0; $part * self::PART_BYTES < $length; $part++ ) {
			$written = $wpdb->insert(
				$table,
				array(
					'media_id' => $id,
					'part'     => $part,
					'content'  => substr( $ciphertext, $part * self::PART_BYTES, self::PART_BYTES ),
				)
			);
			if ( 1 !== $written ) {
				throw new RuntimeException( 'media-database-write-failed' );
			}
		}
	}

	/**
	 * Check that a file and its notice are there as a whole before they are reported as saved. When
	 * the database drops the connection, WordPress connects again and repeats only the statement that
	 * failed: what the transaction wrote before that is gone, and nothing else would tell.
	 *
	 * @param string $id         Private-media identifier.
	 * @param int    $length     Bytes of its ciphertext.
	 * @param string $owner_type Whose file it is.
	 * @throws RuntimeException When its notice, its row or a part is missing.
	 */
	private static function assert_stored( string $id, int $length, string $owner_type ): void {
		global $wpdb;

		Db::clear_error();
		$stored = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(LENGTH(content)) FROM %i WHERE media_id IN (SELECT id FROM %i WHERE id = %s AND owner_id IN (SELECT id FROM %i))',
				Installer::table( 'private_media_parts' ),
				Installer::table( 'private_media' ),
				$id,
				self::notice_table( $owner_type )
			)
		);
		if ( Db::has_error() || (string) $length !== (string) $stored ) {
			throw new RuntimeException( 'media-database-write-failed' );
		}
	}

	/**
	 * Read a file's ciphertext from the database.
	 *
	 * @param string $id Private-media identifier.
	 * @throws RuntimeException When it is missing or cannot be read.
	 */
	private static function read_parts( string $id ): string {
		global $wpdb;

		Db::clear_error();
		$parts = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT content FROM %i WHERE media_id = %s ORDER BY part LIMIT %d',
				Installer::table( 'private_media_parts' ),
				$id,
				intdiv( self::MAX_CIPHERTEXT_FILE_BYTES, self::PART_BYTES ) + 1
			)
		);
		if ( Db::has_error() || ! is_array( $parts ) ) {
			throw new RuntimeException( 'media-database-read-failed' );
		}
		// The last result holds the whole file a second time, and decrypting needs the room.
		$wpdb->flush();
		if ( array() === $parts ) {
			throw new RuntimeException( 'media-file-unavailable' );
		}
		return implode( '', $parts );
	}

	/**
	 * Read a notice file's ciphertext from the private folder, where it was kept before schema 1.0.90.
	 *
	 * @param string $storage_ref Decrypted file name.
	 * @throws RuntimeException When it is missing or cannot be read.
	 */
	private static function read_file_in_folder( string $storage_ref ): string {
		$path = self::path_from_ref( $storage_ref, self::storage_root( false ) );
		if ( ! is_file( $path ) || is_link( $path ) ) {
			throw new RuntimeException( 'media-file-unavailable' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing filesystem warnings.
		$file_size = @filesize( $path );
		if ( false === $file_size || $file_size < 1 || $file_size > self::MAX_CIPHERTEXT_FILE_BYTES ) {
			throw new RuntimeException( 'media-file-size-invalid' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified local encrypted file.
		$ciphertext = @file_get_contents( $path );
		if ( ! is_string( $ciphertext ) || strlen( $ciphertext ) !== $file_size ) {
			throw new RuntimeException( 'media-file-read-failed' );
		}
		return $ciphertext;
	}

	/**
	 * Delete the ciphertext of a file that was removed or whose notice is gone.
	 * A file that is still in use keeps it, as hard_delete_tombstoned_metadata() keeps its row.
	 *
	 * @param string $id Private-media identifier.
	 * @throws RuntimeException When it cannot be deleted.
	 */
	private static function delete_parts( string $id ): void {
		global $wpdb;

		self::assert_id( $id );
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE media_id = %s AND media_id IN (SELECT id FROM %i WHERE deleted_at IS NOT NULL)',
				Installer::table( 'private_media_parts' ),
				$id,
				Installer::table( 'private_media' )
			)
		);
		if ( false === $deleted ) {
			throw new RuntimeException( 'media-delete-failed' );
		}
	}

	/**
	 * Delete parts of files that are not known: left by a lost connection, or by a backup from before
	 * this table that was put back. Uploads hold the storage lock until they are saved, and so must
	 * the caller, so what has no row here never gets one.
	 *
	 * @param int $limit Most files to clean up at a time; the next run goes on.
	 * @throws RuntimeException When they cannot be read or deleted.
	 */
	private static function delete_unknown_parts( int $limit ): void {
		global $wpdb;

		$table = Installer::table( 'private_media_parts' );
		Db::clear_error();
		$unknown = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT media_id FROM %i WHERE media_id NOT IN (SELECT id FROM %i) LIMIT %d',
				$table,
				Installer::table( 'private_media' ),
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $unknown ) ) {
			throw new RuntimeException( 'media-cleanup-query-failed' );
		}
		foreach ( $unknown as $id ) {
			if ( false === $wpdb->delete( $table, array( 'media_id' => (string) $id ) ) ) {
				throw new RuntimeException( 'media-delete-failed' );
			}
		}
	}

	/**
	 * Build safe HTTP headers for an attachment download response.
	 *
	 * @param string $file_name Safe Unicode filename.
	 * @param string $mime_type Validated canonical MIME type.
	 * @param int    $byte_size Exact payload length in bytes.
	 * @return array<string,string>
	 */
	public static function download_headers( string $file_name, string $mime_type, int $byte_size ): array {
		return array(
			'Cache-Control'           => 'private, no-store, no-cache, must-revalidate, max-age=0',
			'Pragma'                  => 'no-cache',
			'Expires'                 => '0',
			'X-Content-Type-Options'  => 'nosniff',
			'X-Robots-Tag'            => 'noindex, nofollow, noarchive',
			'Content-Security-Policy' => "default-src 'none'; sandbox",
			'Content-Type'            => $mime_type,
			'Content-Length'          => (string) $byte_size,
			'Content-Disposition'     => 'attachment; filename="' . self::ascii_file_name( $file_name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $file_name ),
		);
	}

	/**
	 * Tombstone one notice file inside the caller's SQL transaction; its
	 * ciphertext is deleted after commit_filesystem_changes().
	 *
	 * @param string $announcement_id Owning announcement identifier.
	 * @param string $media_id        Attachment identifier.
	 * @throws RuntimeException When the attachment is not found or cannot be tombstoned.
	 */
	public static function tombstone_announcement_attachment_in_transaction( string $announcement_id, string $media_id ): void {
		global $wpdb;

		self::assert_id( $announcement_id );
		self::assert_id( $media_id );
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %s AND owner_type = %s AND owner_id = %s AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
				$table,
				$media_id,
				self::OWNER_TYPE_ANNOUNCEMENT,
				$announcement_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'media-unavailable' );
		}
		$now     = current_time( 'mysql', true );
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL',
				$table,
				'deleted',
				$now,
				$now,
				(string) $row['id']
			)
		);
		if ( false === $updated ) {
			throw new RuntimeException( 'media-tombstone-failed' );
		}
		self::queue_committed_delete( $row );
	}

	/**
	 * Tombstone all live attachments for an announcement inside the caller's transaction.
	 *
	 * @param string $announcement_id Announcement identifier.
	 * @param string $status          Terminal private-media status.
	 * @throws RuntimeException When the terminal status is invalid or rows cannot be tombstoned.
	 */
	public static function tombstone_announcement_in_transaction( string $announcement_id, string $status = 'deleted' ): void {
		global $wpdb;
		if ( ! in_array( $status, array( 'deleted', 'rejected', 'cancelled', 'orphaned' ), true ) ) {
			throw new RuntimeException( 'media-status-invalid' );
		}
		self::assert_id( $announcement_id );
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE owner_type = %s AND owner_id = %s AND deleted_at IS NULL FOR UPDATE',
				$table,
				self::OWNER_TYPE_ANNOUNCEMENT,
				$announcement_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$now = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL',
					$table,
					$status,
					$now,
					$now,
					(string) $row['id']
				)
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'media-tombstone-failed' );
			}
			self::queue_committed_delete( $row );
		}
	}

	/**
	 * Configuration and fail-closed status for maintenance task-card PDFs.
	 *
	 * @param bool $check_memory False inside the request that carries a PDF: it is in
	 *                           memory by then, and storing it checks what is left.
	 * @return array{enabled:bool,message:string,maxBytes:int,acceptedTypes:list<string>}
	 * @throws RuntimeException When storage or memory preconditions fail (caught internally).
	 */
	public static function maintenance_configuration( bool $check_memory = true ): array {
		try {
			self::assert_announcement_storage();
			// Notice files are kept in the database; these PDFs need the private folder.
			self::storage_root( true );
			if ( $check_memory && ! self::has_memory_for_announcement_files() ) {
				throw new RuntimeException( 'memory-limit-too-small' );
			}
			return array(
				'enabled'       => true,
				'message'       => __( 'Original task card PDFs (up to 4 MB each) are stored encrypted outside the public web folder.', 'clm-overseer-suite' ),
				'maxBytes'      => self::MAINTENANCE_MAX_BYTES,
				'acceptedTypes' => array( 'application/pdf' ),
			);
		} catch ( Throwable $error ) {
			return array(
				'enabled'       => false,
				'message'       => 'memory-limit-too-small' === $error->getMessage()
					? __( 'Original PDFs can’t be saved because PHP has too little memory. Ask the web host for a memory limit of 256 MB or more. Imported checklists and filled-in PDFs work without it.', 'clm-overseer-suite' )
					: __( 'Original PDFs can’t be saved until CLM_PRIVATE_MEDIA_PATH is set to a private folder outside the public web folder (mode 0700) and the site uses HTTPS. Imported checklists and filled-in PDFs work without it.', 'clm-overseer-suite' ),
				'maxBytes'      => self::MAINTENANCE_MAX_BYTES,
				'acceptedTypes' => array( 'application/pdf' ),
			);
		}
	}

	/**
	 * Encrypt and store one maintenance task-card PDF inside the caller's transaction.
	 *
	 * @param string $card_id    Owning maintenance card ID.
	 * @param int    $created_by WordPress user ID, or 0 for a mobile actor.
	 * @param string $file_name  Client-supplied file name.
	 * @param string $bytes      Raw PDF bytes.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int}
	 * @throws RuntimeException When storage is unavailable, validation fails, or quotas are exceeded.
	 */
	public static function store_maintenance_pdf_in_transaction(
		string $card_id,
		int $created_by,
		string $file_name,
		string $bytes
	): array {
		global $wpdb;

		self::assert_id( $card_id );
		if ( ! self::$quota_lock_held ) {
			throw new RuntimeException( 'media-storage-lock-required' );
		}
		self::assert_announcement_storage();
		if ( self::php_available_memory() < self::MIN_STORE_MEMORY_BYTES ) {
			throw new RuntimeException( 'media-memory-insufficient' );
		}
		$byte_size = strlen( $bytes );
		if ( $byte_size < 1 || $byte_size > self::MAINTENANCE_MAX_BYTES ) {
			throw new RuntimeException( 'media-size-invalid' );
		}
		$file   = self::validate_announcement_file( $file_name, 'application/pdf', $bytes );
		$sha256 = self::content_fingerprint( $bytes );
		$table  = Installer::table( 'private_media' );

		self::tombstone_maintenance_card_in_transaction( $card_id );

		Db::clear_error();
		$site_usage = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS live_rows, COALESCE(SUM(byte_size), 0) AS live_bytes FROM %i WHERE owner_type = %s AND deleted_at IS NULL AND status IN ('active','pending')",
				$table,
				self::OWNER_TYPE_MAINTENANCE_CARD
			),
			ARRAY_A
		);
		if ( ! is_array( $site_usage ) || Db::has_error() ) {
			throw new RuntimeException( 'media-quota-unavailable' );
		}
		$site_rows  = self::nonnegative_database_integer( $site_usage['live_rows'] ?? null );
		$site_bytes = self::nonnegative_database_integer( $site_usage['live_bytes'] ?? null );
		if (
			null === $site_rows
			|| null === $site_bytes
			|| $site_rows + 1 > self::MAX_LIVE_MAINTENANCE_ROWS
			|| $site_bytes + $byte_size > self::MAX_LIVE_MAINTENANCE_BYTES
		) {
			throw new RuntimeException( 'media-quota-exceeded' );
		}

		$root = self::storage_root( true );
		$id   = wp_generate_uuid4();
		self::assert_id( $id );
		$storage_ref      = bin2hex( random_bytes( 24 ) ) . '.clmenc';
		$new_path         = self::path_from_ref( $storage_ref, $root );
		$content_envelope = Crypto::encrypt( $bytes, 'maintenance_media.content', $id, null );
		self::forget( $bytes );
		if ( strlen( $content_envelope ) > self::MAX_CIPHERTEXT_FILE_BYTES ) {
			throw new RuntimeException( 'media-ciphertext-too-large' );
		}
		self::atomic_write( $new_path, $content_envelope );
		self::$delete_after_rollback[] = $new_path;

		$now           = current_time( 'mysql', true );
		$metadata_json = wp_json_encode(
			array(
				'fileName'   => $file['name'],
				'mimeType'   => $file['mime'],
				'byteSize'   => $byte_size,
				'uploadedAt' => gmdate( DATE_ATOM ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		if ( ! is_string( $metadata_json ) ) {
			throw new RuntimeException( 'media-metadata-invalid' );
		}
		$inserted = $wpdb->insert(
			$table,
			array(
				'id'                    => $id,
				'group_id'              => null,
				'owner_type'            => self::OWNER_TYPE_MAINTENANCE_CARD,
				'owner_id'              => $card_id,
				'storage_ref_encrypted' => Crypto::encrypt( $storage_ref, 'maintenance_media.storage_ref', $id, null ),
				'metadata_encrypted'    => Crypto::encrypt( $metadata_json, 'maintenance_media.metadata', $id, null ),
				'encryption_key_id'     => Crypto::key_id(),
				'content_encrypted'     => 1,
				'content_key_id'        => Crypto::key_id(),
				'mime_type'             => $file['mime'],
				'byte_size'             => $byte_size,
				'sha256'                => $sha256,
				'status'                => 'active',
				'created_by'            => $created_by > 0 ? $created_by : null,
				'created_at'            => $now,
				'updated_at'            => $now,
				'deleted_at'            => null,
			)
		);
		if ( false === $inserted ) {
			throw new RuntimeException( 'media-write-failed' );
		}
		self::audit( 'private_media.maintenance_upload', $id, null, 'success' );
		self::$announcement_file_stored = true;
		return array(
			'id'       => $id,
			'fileName' => $file['name'],
			'mimeType' => $file['mime'],
			'byteSize' => $byte_size,
		);
	}

	/**
	 * Read and decrypt the active original PDF belonging to one maintenance card.
	 *
	 * @param string $card_id  Owning maintenance card ID.
	 * @param string $media_id Private-media row ID.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string}
	 * @throws RuntimeException When unavailable or integrity verification fails.
	 */
	public static function read_maintenance_pdf( string $card_id, string $media_id ): array {
		global $wpdb;

		self::assert_id( $card_id );
		self::assert_id( $media_id );
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %s AND owner_type = %s AND owner_id = %s AND status = 'active' AND deleted_at IS NULL LIMIT 1",
				$table,
				$media_id,
				self::OWNER_TYPE_MAINTENANCE_CARD,
				$card_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || Db::has_error() ) {
			throw new RuntimeException( 'media-unavailable' );
		}
		$id          = (string) $row['id'];
		$metadata    = self::decrypt_metadata( $row );
		$storage_ref = Crypto::decrypt( (string) $row['storage_ref_encrypted'], 'maintenance_media.storage_ref', $id, null );
		$path        = self::path_from_ref( $storage_ref, self::storage_root( false ) );
		if ( ! is_file( $path ) || is_link( $path ) ) {
			throw new RuntimeException( 'media-file-unavailable' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing filesystem warnings.
		$file_size = @filesize( $path );
		if ( false === $file_size || $file_size < 1 || $file_size > self::MAX_CIPHERTEXT_FILE_BYTES ) {
			throw new RuntimeException( 'media-file-size-invalid' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified local encrypted file.
		$ciphertext = @file_get_contents( $path );
		if ( ! is_string( $ciphertext ) || strlen( $ciphertext ) !== $file_size ) {
			throw new RuntimeException( 'media-file-read-failed' );
		}
		$plaintext = Crypto::decrypt( $ciphertext, 'maintenance_media.content', $id, null );
		self::forget( $ciphertext );
		if ( strlen( $plaintext ) !== (int) $row['byte_size'] || ! hash_equals( (string) $row['sha256'], self::content_fingerprint( $plaintext ) ) ) {
			self::forget( $plaintext );
			throw new RuntimeException( 'media-integrity-failed' );
		}
		return array(
			'id'       => $id,
			'fileName' => $metadata['fileName'],
			'mimeType' => (string) $row['mime_type'],
			'byteSize' => (int) $row['byte_size'],
			'bytes'    => $plaintext,
		);
	}

	/**
	 * Tombstone any active PDF belonging to a maintenance card inside the caller's transaction.
	 *
	 * @param string $card_id Owning maintenance card ID.
	 * @param string $status  Terminal private-media status.
	 * @throws RuntimeException When the status is invalid or rows cannot be tombstoned.
	 */
	public static function tombstone_maintenance_card_in_transaction( string $card_id, string $status = 'deleted' ): void {
		global $wpdb;
		if ( ! in_array( $status, array( 'deleted', 'rejected', 'cancelled', 'orphaned' ), true ) ) {
			throw new RuntimeException( 'media-status-invalid' );
		}
		self::assert_id( $card_id );
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE owner_type = %s AND owner_id = %s AND deleted_at IS NULL FOR UPDATE',
				$table,
				self::OWNER_TYPE_MAINTENANCE_CARD,
				$card_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$now = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL',
					$table,
					$status,
					$now,
					$now,
					(string) $row['id']
				)
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'media-tombstone-failed' );
			}
			self::queue_committed_delete( $row );
		}
	}

	/**
	 * Validate and stage a public upload inside the caller's SQL transaction.
	 * The caller must hold the public-session and invite row locks.
	 *
	 * @param string              $talk_id   Bound public-talk identifier.
	 * @param int|null            $group_id  Optional authoritative group scope.
	 * @param string              $session_id Bound public-session identifier.
	 * @param string              $invite_id  Bound invitation identifier.
	 * @param array<string,mixed> $payload    Decrypted transport payload.
	 * @return array{id:string,replayed:bool,byteSize:int}
	 * @throws RuntimeException When the upload object has invalid field types.
	 * @throws RuntimeException When the declared file size is invalid.
	 * @throws RuntimeException When the encoded payload exceeds its bound.
	 * @throws RuntimeException When decoded bytes do not match their declared size.
	 * @throws RuntimeException When the bound talk cannot accept public media.
	 * @throws RuntimeException When current talk media cannot be locked safely.
	 * @throws RuntimeException When current storage usage cannot be read.
	 * @throws RuntimeException When accepting the upload would exceed a quota.
	 * @throws RuntimeException When encrypted content exceeds the ciphertext bound.
	 * @throws RuntimeException When metadata JSON cannot be encoded.
	 * @throws RuntimeException When media metadata cannot be inserted.
	 * @throws RuntimeException When replaced pending media cannot be tombstoned.
	 */
	public static function store_pending(
		string $talk_id,
		?int $group_id,
		string $session_id,
		string $invite_id,
		array &$payload
	): array {
		global $wpdb;

		self::assert_id( $talk_id );
		self::assert_id( $session_id );
		self::assert_id( $invite_id );
		self::assert_exact_keys( $payload, array( 'fileName', 'mimeType', 'byteSize', 'contentBase64' ) );
		if ( ! is_string( $payload['fileName'] ) || ! is_string( $payload['mimeType'] ) || ! is_int( $payload['byteSize'] ) || ! is_string( $payload['contentBase64'] ) ) {
			throw new RuntimeException( 'media-shape-invalid' );
		}
		if ( $payload['byteSize'] < 1 || $payload['byteSize'] > self::MAX_BYTES ) {
			throw new RuntimeException( 'media-size-invalid' );
		}

		$encoded_limit = (int) ceil( self::MAX_BYTES / 3 ) * 4;
		if ( '' === $payload['contentBase64'] || strlen( $payload['contentBase64'] ) > $encoded_limit ) {
			throw new RuntimeException( 'media-encoding-too-large' );
		}
		$bytes                    = self::base64url_decode( $payload['contentBase64'] );
		$payload['contentBase64'] = '';
		if ( false === $bytes || strlen( $bytes ) !== $payload['byteSize'] ) {
			throw new RuntimeException( 'media-content-size-invalid' );
		}
		$byte_size = strlen( $bytes );

		$new_path = '';
		try {
			$file = self::validate_file( $payload['fileName'], $payload['mimeType'], $bytes );
			// Keep the database fingerprint keyed so a database-only compromise
			// cannot confirm guesses about known media files.
			$sha256     = self::content_fingerprint( $bytes );
			$table      = Installer::table( 'private_media' );
			$talk_table = Installer::table( 'public_talks' );
			self::acquire_quota_lock();
			Db::clear_error();
			$talk = $wpdb->get_row(
				$wpdb->prepare( 'SELECT id,date,status FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', $talk_table, $talk_id ),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				throw new RuntimeException( 'talk-lock-query-failed' );
			}
			if ( ! is_array( $talk ) || (string) ( $talk['id'] ?? '' ) !== $talk_id || ! self::talk_is_publicly_available( $talk ) ) {
				throw new RuntimeException( 'talk-unavailable' );
			}

			$rows            = self::lock_live_owner_rows( $table, $talk_id );
			$pending_rows    = array();
			$live_talk_rows  = 0;
			$live_talk_bytes = 0;
			$pending_bytes   = 0;
			foreach ( $rows as $row ) {
				++$live_talk_rows;
				$live_talk_bytes += (int) $row['byte_size'];
				if ( 'pending' === (string) $row['status'] ) {
					$pending_rows[] = $row;
					$pending_bytes += (int) $row['byte_size'];
				}
			}
			foreach ( $rows as $row ) {
				if ( 'pending' !== (string) $row['status'] || ! hash_equals( (string) $row['sha256'], $sha256 ) || (int) $row['byte_size'] !== $byte_size ) {
					continue;
				}
				$metadata = self::decrypt_metadata( $row );
				if ( (string) ( $metadata['sessionId'] ?? '' ) === $session_id && (string) ( $metadata['inviteId'] ?? '' ) === $invite_id ) {
					return array(
						'id'       => (string) $row['id'],
						'replayed' => true,
						'byteSize' => (int) $row['byte_size'],
					);
				}
			}

			Db::clear_error();
			$site_usage = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS live_rows, COALESCE(SUM(byte_size), 0) AS live_bytes FROM %i WHERE owner_type = %s AND deleted_at IS NULL AND status IN ('active','pending')",
					$table,
					self::OWNER_TYPE
				),
				ARRAY_A
			);
			if (
				! is_array( $site_usage )
				|| Db::has_error()
				|| ! array_key_exists( 'live_rows', $site_usage )
				|| ! array_key_exists( 'live_bytes', $site_usage )
			) {
				throw new RuntimeException( 'media-quota-unavailable' );
			}
			$site_rows  = self::nonnegative_database_integer( $site_usage['live_rows'] );
			$site_bytes = self::nonnegative_database_integer( $site_usage['live_bytes'] );
			if ( null === $site_rows || null === $site_bytes || $site_rows < $live_talk_rows || $site_bytes < $live_talk_bytes ) {
				throw new RuntimeException( 'media-quota-unavailable' );
			}
			$projected_talk_rows  = $live_talk_rows - count( $pending_rows ) + 1;
			$projected_talk_bytes = $live_talk_bytes - $pending_bytes + $byte_size;
			$projected_site_rows  = $site_rows - count( $pending_rows ) + 1;
			$projected_site_bytes = $site_bytes - $pending_bytes + $byte_size;
			if (
				$projected_talk_rows > self::MAX_LIVE_ROWS_PER_TALK
				|| $projected_talk_bytes > self::MAX_LIVE_BYTES_PER_TALK
				|| $projected_site_rows > self::MAX_LIVE_SITE_ROWS
				|| $projected_site_bytes > self::MAX_LIVE_SITE_BYTES
			) {
				throw new RuntimeException( 'media-quota-exceeded' );
			}

			$root = self::storage_root( true );
			$id   = wp_generate_uuid4();
			self::assert_id( $id );
			$storage_ref      = bin2hex( random_bytes( 24 ) ) . '.clmenc';
			$new_path         = self::path_from_ref( $storage_ref, $root );
			$content_envelope = Crypto::encrypt( $bytes, 'talk_media.content', $id, $group_id );
			self::forget( $bytes );
			if ( strlen( $content_envelope ) > self::MAX_CIPHERTEXT_FILE_BYTES ) {
				throw new RuntimeException( 'media-ciphertext-too-large' );
			}
			self::atomic_write( $new_path, $content_envelope );
			self::$delete_after_rollback[] = $new_path;

			$now           = current_time( 'mysql', true );
			$metadata_json = wp_json_encode(
				array(
					'fileName'   => $file['name'],
					'mimeType'   => $file['mime'],
					'byteSize'   => $byte_size,
					'sessionId'  => $session_id,
					'inviteId'   => $invite_id,
					'uploadedAt' => gmdate( DATE_ATOM ),
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			if ( ! is_string( $metadata_json ) ) {
				throw new RuntimeException( 'media-metadata-invalid' );
			}

			$inserted = $wpdb->insert(
				$table,
				array(
					'id'                    => $id,
					'group_id'              => $group_id,
					'owner_type'            => self::OWNER_TYPE,
					'owner_id'              => $talk_id,
					'storage_ref_encrypted' => Crypto::encrypt( $storage_ref, 'talk_media.storage_ref', $id, $group_id ),
					'metadata_encrypted'    => Crypto::encrypt( $metadata_json, 'talk_media.metadata', $id, $group_id ),
					'encryption_key_id'     => Crypto::key_id(),
					'content_encrypted'     => 1,
					'content_key_id'        => Crypto::key_id(),
					'mime_type'             => $file['mime'],
					'byte_size'             => $byte_size,
					'sha256'                => $sha256,
					'status'                => 'pending',
					'created_by'            => null,
					'created_at'            => $now,
					'updated_at'            => $now,
					'deleted_at'            => null,
				)
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'media-write-failed' );
			}

			foreach ( $pending_rows as $row ) {
				// A staged replacement must not remove the currently active file
				// until confirmation. Only one pending upload may exist for a talk,
				// including across repeated sessions for the same invite.
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'replaced', deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL",
						$table,
						$now,
						$now,
						(string) $row['id']
					)
				);
				if ( false === $updated ) {
					throw new RuntimeException( 'media-replacement-failed' );
				}
				self::queue_committed_delete( $row );
			}

			return array(
				'id'       => $id,
				'replayed' => false,
				'byteSize' => $byte_size,
			);
		} finally {
			self::forget( $bytes );
			$payload['contentBase64'] = '';
		}
	}

	/**
	 * Activate only a pending file uploaded through this exact invite session.
	 * Must be called from the confirmation transaction after its talk row lock.
	 *
	 * @param string   $talk_id    Public-talk identifier.
	 * @param int|null $group_id   Optional authoritative group scope.
	 * @param string   $session_id Bound public-session identifier.
	 * @param string   $invite_id  Bound invitation identifier.
	 * @param bool     $has_media  Whether the confirmation declares media.
	 * @return string|null Activated media identifier.
	 * @throws RuntimeException When replaced media cannot be tombstoned.
	 * @throws RuntimeException When current talk media cannot be locked safely.
	 * @throws RuntimeException When selected pending media cannot be activated.
	 * @throws RuntimeException When the talk-media link cannot be updated.
	 */
	public static function activate_for_confirmation(
		string $talk_id,
		?int $group_id,
		string $session_id,
		string $invite_id,
		bool $has_media
	): ?string {
		global $wpdb;
		$table      = Installer::table( 'private_media' );
		$talk_table = Installer::table( 'public_talks' );
		$rows       = self::lock_live_owner_rows( $table, $talk_id );
		$selected   = null;
		if ( $has_media ) {
			foreach ( $rows as $row ) {
				if ( 'pending' !== (string) $row['status'] ) {
					continue;
				}
				$metadata = self::decrypt_metadata( $row );
				if ( (string) ( $metadata['sessionId'] ?? '' ) === $session_id && (string) ( $metadata['inviteId'] ?? '' ) === $invite_id ) {
					$selected = $row;
					break;
				}
			}
		}

		$now = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			if ( null !== $selected && (string) $row['id'] === (string) $selected['id'] ) {
				continue;
			}
			if ( ! in_array( (string) $row['status'], array( 'active', 'pending' ), true ) ) {
				continue;
			}
			if ( 'active' === (string) $row['status'] ) {
				// Preserve the prior active file when the response says it still has
				// media but this particular session did not upload a replacement.
				if ( $has_media && null === $selected ) {
					continue;
				}
			} else {
				$metadata = self::decrypt_metadata( $row );
				if ( (string) ( $metadata['sessionId'] ?? '' ) !== $session_id || (string) ( $metadata['inviteId'] ?? '' ) !== $invite_id ) {
					continue;
				}
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'replaced', deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL",
					$table,
					$now,
					$now,
					(string) $row['id']
				)
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'media-activation-cleanup-failed' );
			}
			self::queue_committed_delete( $row );
		}

		$media_id = null;
		if ( null !== $selected ) {
			$activated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'active', updated_at = %s WHERE id = %s AND status = 'pending' AND deleted_at IS NULL",
					$table,
					$now,
					(string) $selected['id']
				)
			);
			if ( 1 !== $activated ) {
				throw new RuntimeException( 'media-activation-failed' );
			}
			$media_id = (string) $selected['id'];
		}

		if ( null !== $selected || ! $has_media ) {
			$talk_updated = $wpdb->update(
				$talk_table,
				array( 'media_id' => $media_id ),
				array( 'id' => $talk_id ),
				array( '%s' ),
				array( '%s' )
			);
			if ( false === $talk_updated ) {
				throw new RuntimeException( 'talk-media-link-failed' );
			}
		}
		return $media_id;
	}

	/**
	 * Lock and validate every non-tombstoned media row for one talk.
	 *
	 * Fetching one row beyond the supported live-row invariant makes database
	 * corruption fail closed without allowing an unbounded result into PHP. The
	 * transaction must abort when the read fails, overflows, or returns a row that
	 * cannot safely participate in replay, quota, link, or tombstone decisions.
	 *
	 * @param string $table   Private-media table name.
	 * @param string $talk_id Public-talk identifier.
	 * @return list<array<string,mixed>> Locked validated rows.
	 * @throws RuntimeException When the locking read fails.
	 * @throws RuntimeException When the live-row cardinality invariant is exceeded.
	 * @throws RuntimeException When a locked row is malformed or inconsistent.
	 */
	private static function lock_live_owner_rows( string $table, string $talk_id ): array {
		global $wpdb;
		$limit = self::MAX_LIVE_ROWS_PER_TALK + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE owner_type = %s AND owner_id = %s AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT %d FOR UPDATE',
				$table,
				self::OWNER_TYPE,
				$talk_id,
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		if ( count( $rows ) > self::MAX_LIVE_ROWS_PER_TALK ) {
			throw new RuntimeException( 'media-lock-cardinality-exceeded' );
		}

		$validated = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || array_is_list( $row ) ) {
				throw new RuntimeException( 'media-lock-row-invalid' );
			}
			foreach ( array( 'id', 'group_id', 'owner_type', 'owner_id', 'storage_ref_encrypted', 'metadata_encrypted', 'byte_size', 'sha256', 'status', 'deleted_at' ) as $field ) {
				if ( ! array_key_exists( $field, $row ) ) {
					throw new RuntimeException( 'media-lock-row-invalid' );
				}
			}

			$id          = $row['id'];
			$group_id    = $row['group_id'];
			$byte_size   = self::nonnegative_database_integer( $row['byte_size'] );
			$status      = $row['status'];
			$fingerprint = $row['sha256'];
			if ( ! is_string( $id ) ) {
				throw new RuntimeException( 'media-lock-row-invalid' );
			}
			try {
				self::assert_id( $id );
			} catch ( RuntimeException ) {
				throw new RuntimeException( 'media-lock-row-invalid' );
			}
			if (
				self::OWNER_TYPE !== $row['owner_type']
				|| $talk_id !== $row['owner_id']
				|| null !== $row['deleted_at']
				|| ! is_string( $status )
				|| ! in_array( $status, array( 'active', 'pending' ), true )
				|| ! is_string( $row['storage_ref_encrypted'] )
				|| '' === $row['storage_ref_encrypted']
				|| ! is_string( $row['metadata_encrypted'] )
				|| '' === $row['metadata_encrypted']
				|| null === $byte_size
				|| $byte_size < 1
				|| $byte_size > self::MAX_BYTES
				|| ! is_string( $fingerprint )
				|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $fingerprint )
			) {
				throw new RuntimeException( 'media-lock-row-invalid' );
			}
			if ( null !== $group_id ) {
				$parsed_group_id = self::nonnegative_database_integer( $group_id );
				if ( null === $parsed_group_id || $parsed_group_id < 1 || $parsed_group_id > 65535 ) {
					throw new RuntimeException( 'media-lock-row-invalid' );
				}
			}
			$validated[] = $row;
		}

		return $validated;
	}

	/**
	 * Parse an unsigned database integer without lossy casts or overflow.
	 *
	 * @param mixed $value Database scalar.
	 * @return int|null Parsed integer, or null when its representation is unsafe.
	 */
	private static function nonnegative_database_integer( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]+$/', $value ) ) {
			return null;
		}
		$digits = ltrim( $value, '0' );
		if ( '' === $digits ) {
			return 0;
		}
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
			return null;
		}
		return (int) $digits;
	}

	/**
	 * Tombstone all live media for a talk inside the caller's transaction.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @param string $status  Terminal private-media status.
	 * @throws RuntimeException When the terminal status is not allowlisted.
	 * @throws RuntimeException When live media cannot be locked.
	 * @throws RuntimeException When live media cannot be tombstoned.
	 * @throws RuntimeException When the talk-media link cannot be cleared.
	 */
	public static function tombstone_owner_in_transaction( string $talk_id, string $status = 'deleted' ): void {
		global $wpdb;
		if ( ! in_array( $status, array( 'deleted', 'rejected', 'cancelled', 'orphaned' ), true ) ) {
			throw new RuntimeException( 'media-status-invalid' );
		}
		$table = Installer::table( 'private_media' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE owner_type = %s AND owner_id = %s AND deleted_at IS NULL FOR UPDATE',
				$table,
				self::OWNER_TYPE,
				$talk_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new RuntimeException( 'media-lock-query-failed' );
		}
		$now = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, deleted_at = %s, updated_at = %s WHERE id = %s AND deleted_at IS NULL',
					$table,
					$status,
					$now,
					$now,
					(string) $row['id']
				)
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'media-tombstone-failed' );
			}
			self::queue_committed_delete( $row );
		}
		$talk_updated = $wpdb->update( Installer::table( 'public_talks' ), array( 'media_id' => null ), array( 'id' => $talk_id ), array( '%s' ), array( '%s' ) );
		if ( false === $talk_updated ) {
			throw new RuntimeException( 'talk-media-unlink-failed' );
		}
	}

	/**
	 * Finalize filesystem work only after the caller has committed SQL.
	 *
	 * Interactive mutations remain best effort after their database commit.
	 * Retention cleanup opts into aggregate failure reporting after every queued
	 * row has been attempted, allowing cron health to expose a persistent
	 * storage problem without starving later rows in the same batch.
	 *
	 * @param bool $require_complete Whether any queued deletion failure must throw.
	 * @throws RuntimeException When complete cleanup was required but any row failed.
	 */
	public static function commit_filesystem_changes( bool $require_complete = false ): void {
		$failed = false;
		try {
			self::$delete_after_rollback = array();
			$rows                        = self::$delete_after_commit;
			self::$delete_after_commit   = array();
			foreach ( $rows as $row ) {
				if ( ! self::delete_row_file( $row ) ) {
					$failed = true;
				}
			}
			if ( $require_complete && $failed ) {
				throw new RuntimeException( 'media-delete-batch-failed' );
			}
		} finally {
			self::release_quota_lock();
		}
	}

	/**
	 * Leave every file as it is when nobody can tell whether COMMIT succeeded.
	 * cleanup_orphans() later removes files without a row and files of deleted rows.
	 */
	public static function leave_filesystem_changes(): void {
		self::$delete_after_rollback = array();
		self::$delete_after_commit   = array();
		self::release_quota_lock();
	}

	/** Restore filesystem consistency after a caller rolls SQL back. */
	public static function rollback_filesystem_changes(): void {
		try {
			$paths                       = self::$delete_after_rollback;
			self::$delete_after_rollback = array();
			self::$delete_after_commit   = array();
			foreach ( $paths as $path ) {
				self::safe_unlink( $path );
			}
		} finally {
			self::release_quota_lock();
		}
	}

	/**
	 * Return the POST contract for an authenticated overseer browser session.
	 * Existing confirmation-detail APIs can include this without exposing a URL.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @return array{method:string,action:string,fields:array<string,string>}|null
	 */
	public static function download_contract_for_talk( string $talk_id ): ?array {
		global $wpdb;
		$permission = Access::permission( 'clm_manage_public_talks' );
		if ( is_wp_error( $permission ) ) {
			return null;
		}
		if ( is_wp_error( Sensitive_Access::require_browser_session() ) ) {
			return null;
		}
		$table = Installer::table( 'private_media' );
		$talks = Installer::table( 'public_talks' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT m.id,m.group_id FROM %i m INNER JOIN %i t ON t.id = m.owner_id AND t.media_id = m.id WHERE m.owner_type = %s AND m.owner_id = %s AND m.status = 'active' AND m.deleted_at IS NULL AND t.status <> 'cancelled' LIMIT 1",
				$table,
				$talks,
				self::OWNER_TYPE,
				$talk_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! self::user_can_media_group( null === $row['group_id'] ? null : (int) $row['group_id'] ) ) {
			return null;
		}
		$id = (string) $row['id'];
		return array(
			'method' => 'POST',
			'action' => admin_url( 'admin-post.php' ),
			'fields' => array(
				'action'   => 'clm_private_media_download',
				'media_id' => $id,
				'_wpnonce' => wp_create_nonce( 'clm_private_media_download_' . $id ),
			),
		);
	}

	/**
	 * Stream an authenticated, scope-checked private-media download.
	 *
	 * @throws RuntimeException When the request method is not POST.
	 * @throws RuntimeException When nonce verification fails.
	 * @throws RuntimeException When the user lacks the required capability.
	 * @throws RuntimeException When browser-session authorization is absent.
	 * @throws RuntimeException When active media metadata is unavailable.
	 * @throws RuntimeException When the user lacks the media's group scope.
	 * @throws RuntimeException When the encrypted file is unavailable.
	 * @throws RuntimeException When the encrypted file size is invalid.
	 * @throws RuntimeException When the encrypted file cannot be read exactly.
	 * @throws RuntimeException When authenticated plaintext integrity fails.
	 * @throws RuntimeException When the required download audit cannot be written.
	 */
	public static function handle_download(): never {
		$id       = isset( $_POST['media_id'] ) ? sanitize_text_field( wp_unslash( $_POST['media_id'] ) ) : '';
		$audit_id = '';
		$outcome  = 'failure';
		$group_id = null;
		try {
			if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
				throw new RuntimeException( 'method-not-allowed' );
			}
			self::assert_id( $id );
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'clm_private_media_download_' . $id ) ) {
				throw new RuntimeException( 'nonce-invalid' );
			}
			$permission = Access::permission( 'clm_manage_public_talks' );
			if ( is_wp_error( $permission ) ) {
				throw new RuntimeException( 'capability-denied' );
			}
			$session = Sensitive_Access::require_browser_session();
			if ( is_wp_error( $session ) ) {
				throw new RuntimeException( 'browser-session-required' );
			}

			global $wpdb;
			$table = Installer::table( 'private_media' );
			$talks = Installer::table( 'public_talks' );
			$row   = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT m.*,t.status AS owner_status FROM %i m INNER JOIN %i t ON t.id = m.owner_id AND t.media_id = m.id WHERE m.id = %s AND m.owner_type = %s AND m.status = 'active' AND m.deleted_at IS NULL LIMIT 1",
					$table,
					$talks,
					$id,
					self::OWNER_TYPE
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) || 'cancelled' === (string) $row['owner_status'] ) {
				throw new RuntimeException( 'media-unavailable' );
			}
			// Use the canonical stored ID for every AEAD context. WordPress tables
			// commonly use case-insensitive collations, so the request spelling must
			// never become encryption AAD after the row has been resolved.
			$id       = (string) $row['id'];
			$audit_id = $id;
			$group_id = null === $row['group_id'] ? null : (int) $row['group_id'];
			if ( ! self::user_can_media_group( $group_id ) ) {
				throw new RuntimeException( 'scope-denied' );
			}

			$metadata    = self::decrypt_metadata( $row );
			$storage_ref = Crypto::decrypt( (string) $row['storage_ref_encrypted'], 'talk_media.storage_ref', $id, $group_id );
			$path        = self::path_from_ref( $storage_ref, self::storage_root( false ) );
			if ( ! is_file( $path ) || is_link( $path ) ) {
				throw new RuntimeException( 'media-file-unavailable' );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing filesystem warnings; the return value is checked and the public response is generic.
			$file_size = @filesize( $path );
			if ( false === $file_size || $file_size < 1 || $file_size > self::MAX_CIPHERTEXT_FILE_BYTES ) {
				throw new RuntimeException( 'media-file-size-invalid' );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This is a verified local encrypted file, not a remote URL; exact read length is checked below.
			$ciphertext = @file_get_contents( $path );
			if ( ! is_string( $ciphertext ) || strlen( $ciphertext ) !== $file_size ) {
				throw new RuntimeException( 'media-file-read-failed' );
			}
			$plaintext = Crypto::decrypt( $ciphertext, 'talk_media.content', $id, $group_id );
			self::forget( $ciphertext );
			if ( strlen( $plaintext ) !== (int) $row['byte_size'] || strlen( $plaintext ) > self::MAX_BYTES || ! hash_equals( (string) $row['sha256'], self::content_fingerprint( $plaintext ) ) ) {
				self::forget( $plaintext );
				throw new RuntimeException( 'media-integrity-failed' );
			}

			$file_name = self::download_file_name( (string) ( $metadata['fileName'] ?? 'media' ), (string) $row['mime_type'] );
			$outcome   = 'success';
			if ( ! self::audit( 'private_media.download', $audit_id, $group_id, $outcome ) ) {
				$outcome = 'failure';
				self::forget( $plaintext );
				throw new RuntimeException( 'audit-unavailable' );
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			nocache_headers();
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
			header( 'Content-Security-Policy: default-src \'none\'; sandbox' );
			header( 'Content-Type: ' . (string) $row['mime_type'] );
			header( 'Content-Length: ' . strlen( $plaintext ) );
			header( 'Content-Disposition: attachment; filename="' . self::ascii_file_name( $file_name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $file_name ) );
			echo $plaintext; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- authenticated binary attachment.
			self::forget( $plaintext );
			exit;
		} catch ( Throwable $error ) {
			if ( isset( $plaintext ) ) {
				self::forget( $plaintext );
			}
			self::audit( 'private_media.download', $audit_id, $group_id, $outcome );
			status_header( 403 );
			nocache_headers();
			header( 'Cache-Control: private, no-store, max-age=0' );
			wp_die(
				esc_html__( 'This private file is unavailable or you are not authorized to retrieve it.', 'clm-overseer-suite' ),
				esc_html__( 'Private file unavailable', 'clm-overseer-suite' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Stream an authenticated WordPress admin download for a Notice Board attachment.
	 *
	 * @throws RuntimeException Internally when the notice is not showing; converted to 403 response.
	 */
	public static function handle_announcement_download(): never {
		self::stream_notice_file(
			'clm_announcement_attachment_download_',
			static function ( string $announcement_id, string $media_id ): array {
				if ( ! Domain\Announcements::can_access_notice( $announcement_id, array( 'canManage' => true ) ) ) {
					throw new RuntimeException( 'media-unavailable' );
				}
				return self::read_announcement_attachment( $announcement_id, $media_id );
			}
		);
	}

	/** Stream a file of a notice that waits for approval, to its author and to who approves it. */
	public static function handle_proposal_download(): never {
		self::stream_notice_file(
			'clm_notice_proposal_attachment_download_',
			static fn( string $proposal_id, string $media_id ): array => Domain\Announcements::admin_proposed_file( wp_get_current_user(), $proposal_id, $media_id )
		);
	}

	/**
	 * Check a download from the Notice Board page in WordPress, and stream it.
	 *
	 * @param string   $nonce_action Start of the nonce's action; the two identifiers follow.
	 * @param callable $read         Reads the file by its notice's identifier and its own, for this account.
	 * @phpstan-param callable(string,string):array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string} $read
	 * @throws RuntimeException Internally when request authorization fails; converted to 403 response.
	 */
	private static function stream_notice_file( string $nonce_action, callable $read ): never {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked below, with both identifiers in its action.
		$announcement_id = isset( $_POST['announcement_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['announcement_id'] ) ) : '';
		$media_id        = isset( $_POST['media_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['media_id'] ) ) : '';
		$nonce           = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		try {
			if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
				throw new RuntimeException( 'method-not-allowed' );
			}
			self::assert_id( $announcement_id );
			self::assert_id( $media_id );
			if ( ! wp_verify_nonce( $nonce, $nonce_action . $announcement_id . '_' . $media_id ) ) {
				throw new RuntimeException( 'nonce-invalid' );
			}
			if ( true !== Domain\Announcements::screen_permission() ) {
				throw new RuntimeException( 'capability-denied' );
			}
			$session = Sensitive_Access::require_browser_session();
			if ( is_wp_error( $session ) ) {
				throw new RuntimeException( 'browser-session-required' );
			}
			$file      = $read( $announcement_id, $media_id );
			$plaintext = $file['bytes'];
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			nocache_headers();
			foreach ( self::download_headers( $file['fileName'], $file['mimeType'], $file['byteSize'] ) as $header => $value ) {
				header( $header . ': ' . $value );
			}
			echo $plaintext; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- authenticated binary attachment.
			self::forget( $plaintext );
			exit;
		} catch ( Throwable ) {
			if ( isset( $plaintext ) ) {
				self::forget( $plaintext );
			}
			status_header( 403 );
			nocache_headers();
			header( 'Cache-Control: private, no-store, max-age=0' );
			wp_die(
				esc_html__( 'This notice attachment is unavailable or you are not authorized to retrieve it.', 'clm-overseer-suite' ),
				esc_html__( 'Attachment unavailable', 'clm-overseer-suite' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Run bounded cleanup of unconfirmed uploads and tombstoned ciphertext.
	 *
	 * The two independently bounded row classes prevent a permanently failing
	 * tombstone from starving newly expired pending uploads. Failed committed
	 * deletions move to the end of the retry window after every selected row has
	 * been attempted.
	 *
	 * @param int $limit Maximum metadata rows handled per cleanup class.
	 * @throws RuntimeException Internally when the cleanup transaction cannot start.
	 * @throws RuntimeException Internally when cleanup rows cannot be read.
	 * @throws RuntimeException Internally when an orphan row cannot be tombstoned.
	 * @throws RuntimeException Internally when the cleanup transaction cannot commit.
	 */
	public static function cleanup_orphans( int $limit = self::CLEANUP_LIMIT ): void {
		global $wpdb;
		$table            = Installer::table( 'private_media' );
		$limit            = max( 1, min( self::CLEANUP_LIMIT, $limit ) );
		$cutoff           = gmdate( 'Y-m-d H:i:s', time() - self::PENDING_TTL );
		$transaction_open = false;
		try {
			// Serialize reconciliation with uploads. store_pending() takes this lock
			// before creating either a temp or final ciphertext file and holds it
			// until its database transaction commits or rolls back.
			self::acquire_quota_lock();
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'media-cleanup-transaction-failed' );
			}
			$transaction_open = true;
			Db::clear_error();
			$deleted_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE (deleted_at IS NOT NULL OR status = 'purged')
					   AND status IN ('replaced','deleted','rejected','cancelled','orphaned','purged')
					 ORDER BY updated_at ASC,id ASC
					 LIMIT %d FOR UPDATE",
					$table,
					$limit
				),
				ARRAY_A
			);
			if ( ! is_array( $deleted_rows ) || Db::has_error() ) {
				throw new RuntimeException( 'media-cleanup-query-failed' );
			}
			Db::clear_error();
			$pending_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE status = 'pending' AND deleted_at IS NULL AND created_at < %s
					 ORDER BY created_at ASC,id ASC
					 LIMIT %d FOR UPDATE",
					$table,
					$cutoff,
					$limit
				),
				ARRAY_A
			);
			if ( ! is_array( $pending_rows ) || Db::has_error() ) {
				throw new RuntimeException( 'media-cleanup-query-failed' );
			}
			foreach ( $deleted_rows as $row ) {
				self::queue_committed_delete( $row );
			}
			$now = current_time( 'mysql', true );
			foreach ( $pending_rows as $row ) {
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'orphaned', deleted_at = %s, updated_at = %s WHERE id = %s AND status = 'pending' AND deleted_at IS NULL",
						$table,
						$now,
						$now,
						(string) $row['id']
					)
				);
				if ( false === $updated ) {
					throw new RuntimeException( 'media-cleanup-write-failed' );
				}
				self::queue_committed_delete( $row );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'media-cleanup-commit-failed' );
			}
			$transaction_open = false;
			$cleanup_failed   = false;
			try {
				self::cleanup_untracked_files( $limit, time() - self::PENDING_TTL );
			} catch ( Throwable ) {
				$cleanup_failed = true;
			}
			try {
				self::delete_unknown_parts( $limit );
			} catch ( Throwable ) {
				$cleanup_failed = true;
			}
			try {
				self::commit_filesystem_changes( true );
			} catch ( Throwable ) {
				$cleanup_failed = true;
			}
			if ( $cleanup_failed ) {
				throw new RuntimeException( 'media-cleanup-files-failed' );
			}
		} catch ( Throwable ) {
			if ( $transaction_open ) {
				$wpdb->query( 'ROLLBACK' );
			}
			self::rollback_filesystem_changes();
			try {
				self::audit( 'private_media.cleanup_failed', '', null, 'failure' );
			} catch ( Throwable $error ) {
				// Preserve the fixed cleanup failure if the best-effort audit sink is unavailable.
				unset( $error );
			}
			throw new RuntimeException( 'media-cleanup-failed' );
		}
	}

	/**
	 * Remove crash-created files that have no retained database reference.
	 * The caller must hold the site media quota lock for the complete scan.
	 *
	 * @param int $limit      Maximum ciphertext files deleted.
	 * @param int $older_than Oldest eligible Unix modification time.
	 * @return int Number of untracked files deleted.
	 * @throws RuntimeException When retained metadata cannot be bounded and read.
	 */
	private static function cleanup_untracked_files( int $limit, int $older_than ): int {
		global $wpdb;

		if ( ! defined( 'CLM_PRIVATE_MEDIA_PATH' ) || ! is_string( CLM_PRIVATE_MEDIA_PATH ) || '' === trim( CLM_PRIVATE_MEDIA_PATH ) ) {
			return 0;
		}
		$root_candidate = self::storage_root_candidate();
		if ( ! file_exists( $root_candidate ) ) {
			return 0;
		}
		$root        = self::storage_root( false );
		$table       = Installer::table( 'private_media' );
		$represented = self::represented_storage_refs( $table, $root );

		return self::reconcile_storage_directory( $root, $represented, $limit, $older_than );
	}

	/**
	 * Read every retained ciphertext reference before filesystem reconciliation.
	 *
	 * @param string $table Fully prefixed private-media table.
	 * @param string $root  Verified private storage root.
	 * @return array<string,bool> Retained final filenames.
	 * @throws RuntimeException When retained metadata cannot be read completely.
	 */
	private static function represented_storage_refs( string $table, string $root ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,owner_type,group_id,storage_ref_encrypted FROM %i WHERE status <> 'purged' AND storage_ref_encrypted <> %s ORDER BY id LIMIT %d",
				$table,
				self::IN_DATABASE,
				self::MAX_PURGE_ENTRIES + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_PURGE_ENTRIES ) {
			throw new RuntimeException( 'media-reconciliation-metadata-unavailable' );
		}

		$represented = array();
		foreach ( $rows as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			self::assert_id( $id );
			$group_id   = null === ( $row['group_id'] ?? null ) ? null : (int) $row['group_id'];
			$owner_type = (string) ( $row['owner_type'] ?? self::OWNER_TYPE );
			$ref        = Crypto::decrypt( (string) ( $row['storage_ref_encrypted'] ?? '' ), self::storage_ref_context( $owner_type ), $id, $group_id );
			self::path_from_ref( $ref, $root );
			$represented[ $ref ] = true;
		}
		return $represented;
	}

	/**
	 * Bounded, age-gated directory reconciliation.
	 *
	 * @param string             $root        Verified private storage root.
	 * @param array<string,bool> $represented Final filenames retained by DB rows.
	 * @param int                $limit       Maximum ciphertext files deleted.
	 * @param int                $older_than  Oldest eligible Unix modification time.
	 * @return int Number of untracked files deleted.
	 * @throws RuntimeException When the storage root is no longer safe.
	 * @throws RuntimeException When an untracked file cannot be deleted.
	 * @throws RuntimeException When deletion cannot be verified.
	 */
	private static function reconcile_storage_directory( string $root, array $represented, int $limit, int $older_than ): int {
		$root_real = realpath( $root );
		if ( false === $root_real || ! is_dir( $root_real ) || is_link( $root ) ) {
			throw new RuntimeException( 'private-media-root-unsafe' );
		}
		$root_real = rtrim( str_replace( '\\', '/', $root_real ), '/' );
		$limit     = max( 1, min( self::CLEANUP_LIMIT, $limit ) );
		$deleted   = 0;
		$scanned   = 0;
		$iterator  = new \FilesystemIterator( $root_real, \FilesystemIterator::SKIP_DOTS );
		foreach ( $iterator as $entry ) {
			if ( ++$scanned > self::FILESYSTEM_SCAN_LIMIT ) {
				break;
			}
			$name     = $entry->getFilename();
			$is_final = 1 === preg_match( '/^[a-f0-9]{48}\.clmenc$/', $name );
			$is_temp  = 1 === preg_match( '/^\.[a-f0-9]{48}\.tmp$/', $name );
			if ( ! $is_final && ! $is_temp ) {
				continue;
			}
			if ( $is_final && isset( $represented[ $name ] ) ) {
				continue;
			}

			$path = $root_real . '/' . $name;
			clearstatcache( true, $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing warnings; failure simply makes this candidate ineligible.
			$modified = @filemtime( $path );
			if ( false === $modified || $modified > $older_than || is_link( $path ) || ! is_file( $path ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact local ciphertext deletion is verified immediately and must not be redirected by filesystem filters.
			if ( ! @unlink( $path ) ) {
				throw new RuntimeException( 'media-orphan-delete-failed' );
			}
			clearstatcache( true, $path );
			if ( file_exists( $path ) ) {
				throw new RuntimeException( 'media-orphan-delete-unverified' );
			}
			++$deleted;
			if ( $limit <= $deleted ) {
				break;
			}
		}

		return $deleted;
	}

	/**
	 * Remove and verify every ciphertext file for an explicitly authorized
	 * uninstall before Installer drops the metadata table. What is kept in the
	 * database goes with its tables.
	 *
	 * This method has no capability/nonce check of its own: it is callable only
	 * from Installer::purge_site(), which requires both the exact per-site option
	 * and CLM_ALLOW_DATA_PURGE === true. Missing keys, an unsafe path, unexpected
	 * directory entries, failed unlink, or a non-empty final directory aborts the
	 * uninstall while the database metadata is still intact.
	 *
	 * @throws RuntimeException When media metadata cannot be read.
	 * @throws RuntimeException When metadata exceeds the bounded purge limit.
	 * @throws RuntimeException When storage is unconfigured while live rows exist.
	 * @throws RuntimeException When the configured purge path is a symbolic link.
	 * @throws RuntimeException When referenced ciphertext is missing.
	 * @throws RuntimeException When the directory cannot be enumerated.
	 * @throws RuntimeException When directory entries exceed the purge limit.
	 * @throws RuntimeException When the directory contains an unexpected entry.
	 * @throws RuntimeException When an entry is not a regular safe file.
	 * @throws RuntimeException When ciphertext cannot be removed.
	 * @throws RuntimeException When ciphertext deletion cannot be verified.
	 * @throws RuntimeException When the directory changes during purge.
	 */
	public static function purge_for_uninstall(): void {
		global $wpdb;

		$table        = Installer::table( 'private_media' );
		$table_exists = $table === $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
		$rows         = array();
		$live_rows    = 0;
		if ( $table_exists ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id,owner_type,group_id,storage_ref_encrypted,status,deleted_at FROM %i WHERE storage_ref_encrypted <> %s ORDER BY id LIMIT %d',
					$table,
					self::IN_DATABASE,
					self::MAX_PURGE_ENTRIES + 1
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				throw new RuntimeException( 'Private media metadata could not be read before purge.' );
			}
			if ( count( $rows ) > self::MAX_PURGE_ENTRIES ) {
				throw new RuntimeException( 'Private media purge exceeds the verified entry limit.' );
			}
			foreach ( $rows as $row ) {
				if ( 'purged' !== (string) $row['status'] ) {
					++$live_rows;
				}
			}
		}

		if ( ! defined( 'CLM_PRIVATE_MEDIA_PATH' ) || ! is_string( CLM_PRIVATE_MEDIA_PATH ) || '' === trim( CLM_PRIVATE_MEDIA_PATH ) ) {
			if ( $live_rows > 0 ) {
				throw new RuntimeException( 'Private media storage must remain configured until encrypted files are purged.' );
			}
			self::clear_metadata_for_uninstall( $table, $table_exists );
			return;
		}

		// Deriving the site directory intentionally requires the retained data
		// key. If the key is missing, do not guess at or recursively delete paths.
		$root_candidate = self::storage_root_candidate();
		if ( is_link( $root_candidate ) ) {
			throw new RuntimeException( 'Private media purge directory is a symbolic link; database removal was aborted.' );
		}
		if ( ! file_exists( $root_candidate ) ) {
			if ( $live_rows > 0 ) {
				throw new RuntimeException( 'Private media ciphertext is missing from its configured purge location.' );
			}
			self::clear_metadata_for_uninstall( $table, $table_exists );
			return;
		}
		$root = self::storage_root( false );

		// Validate every retained database reference while the AAD context and
		// keys still exist. No path is deleted until this complete preflight passes.
		foreach ( $rows as $row ) {
			if ( 'purged' === (string) $row['status'] ) {
				continue;
			}
			$id = (string) $row['id'];
			self::assert_id( $id );
			$group_id   = null === $row['group_id'] ? null : (int) $row['group_id'];
			$owner_type = (string) ( $row['owner_type'] ?? self::OWNER_TYPE );
			$ref        = Crypto::decrypt( (string) $row['storage_ref_encrypted'], self::storage_ref_context( $owner_type ), $id, $group_id );
			self::path_from_ref( $ref, $root );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing warnings; an unreadable directory aborts before metadata deletion.
		$entries = @scandir( $root );
		if ( ! is_array( $entries ) ) {
			throw new RuntimeException( 'Private media directory could not be enumerated for purge.' );
		}
		$entries = array_values( array_diff( $entries, array( '.', '..' ) ) );
		if ( count( $entries ) > self::MAX_PURGE_ENTRIES ) {
			throw new RuntimeException( 'Private media directory exceeds the verified purge limit.' );
		}

		$files = array();
		foreach ( $entries as $entry ) {
			if ( 1 !== preg_match( '/^(?:[a-f0-9]{48}\.clmenc|\.[a-f0-9]{48}\.tmp)$/', $entry ) ) {
				throw new RuntimeException( 'Private media directory contains an unexpected entry; purge was aborted.' );
			}
			$path = $root . '/' . $entry;
			if ( is_link( $path ) || ! is_file( $path ) ) {
				throw new RuntimeException( 'Private media directory contains an unsafe entry; purge was aborted.' );
			}
			$files[] = $path;
		}

		foreach ( $files as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact local ciphertext deletion is verified before metadata removal and must not be redirected by filters.
			if ( ! @unlink( $path ) ) {
				throw new RuntimeException( 'A private media ciphertext file could not be removed; purge was aborted.' );
			}
			clearstatcache( true, $path );
			if ( file_exists( $path ) ) {
				throw new RuntimeException( 'A private media ciphertext file remained after purge.' );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing warnings; failure aborts before metadata removal.
		$remaining = @scandir( $root );
		if ( ! is_array( $remaining ) || array_values( array_diff( $remaining, array( '.', '..' ) ) ) !== array() ) {
			throw new RuntimeException( 'Private media directory changed during purge; database removal was aborted.' );
		}
		self::finalize_uninstall_storage( $root, $table, $table_exists );
	}

	/**
	 * Clear metadata before removing the empty root so failure stays retryable.
	 *
	 * @param string $root         Verified empty storage root.
	 * @param string $table        Fully prefixed private-media table.
	 * @param bool   $table_exists Whether metadata storage exists.
	 * @throws RuntimeException When the empty root cannot be removed.
	 * @throws RuntimeException When root removal cannot be verified.
	 */
	private static function finalize_uninstall_storage( string $root, string $table, bool $table_exists ): void {
		// If the database write fails, the canonical empty directory remains. A
		// retry can repeat reference preflight without mistaking it for lost media.
		self::clear_metadata_for_uninstall( $table, $table_exists );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Exact verified local root removal follows metadata deletion; no credentialed WP_Filesystem transport is appropriate.
		if ( ! @rmdir( $root ) ) {
			throw new RuntimeException( 'The empty private media directory could not be removed.' );
		}
		clearstatcache( true, $root );
		if ( file_exists( $root ) ) {
			throw new RuntimeException( 'The private media directory remained after purge.' );
		}
	}

	/**
	 * Make an explicitly authorized purge safely retryable if a later table DROP
	 * fails. Ciphertext has already been verified absent before its metadata is
	 * removed; a subsequent uninstall attempt must not expect deleted files.
	 *
	 * @param string $table        Fully prefixed private-media table.
	 * @param bool   $table_exists Whether metadata storage exists.
	 * @throws RuntimeException When metadata deletion fails.
	 * @throws RuntimeException When metadata deletion cannot be verified.
	 */
	private static function clear_metadata_for_uninstall( string $table, bool $table_exists ): void {
		global $wpdb;

		if ( ! $table_exists ) {
			return;
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ) ) {
			throw new RuntimeException( 'Private media metadata could not be removed after ciphertext purge.' );
		}
		$remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		if ( '0' !== (string) $remaining ) {
			throw new RuntimeException( 'Private media metadata remained after ciphertext purge.' );
		}
	}

	/**
	 * Validate an allowlisted file name, MIME declaration, extension, and signature.
	 *
	 * @param string $name          Submitted filename.
	 * @param string $declared_mime Submitted MIME type.
	 * @param string $bytes         Decoded file bytes.
	 * @return array{name:string,mime:string} Canonical file metadata.
	 * @throws RuntimeException When the filename is unsafe.
	 * @throws RuntimeException When the declared MIME type is disallowed.
	 * @throws RuntimeException When the filename extension is inconsistent.
	 * @throws RuntimeException When Fileinfo does not match the declaration.
	 */
	private static function validate_file( string $name, string $declared_mime, string $bytes ): array {
		$name = trim( str_replace( '\\', '/', $name ) );
		$name = basename( $name );
		$name = preg_replace( '/[\x00-\x1F\x7F]/u', '', $name ) ?? '';
		$name = preg_replace( '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name ) ?? '';
		if ( '' === $name || str_starts_with( $name, '.' ) || strlen( $name ) > 240 || 1 !== preg_match( '//u', $name ) ) {
			throw new RuntimeException( 'media-name-invalid' );
		}
		$declared_mime = strtolower( trim( $declared_mime ) );
		if ( ! isset( self::ALLOWED_TYPES[ $declared_mime ] ) ) {
			throw new RuntimeException( 'media-type-invalid' );
		}
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, self::ALLOWED_TYPES[ $declared_mime ]['extensions'], true ) ) {
			throw new RuntimeException( 'media-extension-invalid' );
		}
		$finfo    = new \finfo( FILEINFO_MIME_TYPE );
		$detected = strtolower( trim( (string) $finfo->buffer( $bytes ) ) );
		if ( ! in_array( $detected, self::ALLOWED_TYPES[ $declared_mime ]['detected'], true ) ) {
			throw new RuntimeException( 'media-signature-invalid' );
		}
		return array(
			'name' => $name,
			'mime' => $declared_mime,
		);
	}

	/**
	 * Validate a Notice Board attachment filename, MIME type, extension,
	 * Fileinfo signature, and strict magic bytes.
	 *
	 * @param string $name          Submitted filename.
	 * @param string $declared_mime Submitted MIME type.
	 * @param string $bytes         Decoded file bytes.
	 * @return array{name:string,mime:string} Canonical file metadata.
	 * @throws RuntimeException When validation fails.
	 */
	private static function validate_announcement_file( string $name, string $declared_mime, string $bytes ): array {
		$name = self::clean_announcement_file_name( $name );
		if ( '' === $name || str_starts_with( $name, '.' ) ) {
			throw new RuntimeException( 'media-name-invalid' );
		}
		$declared_mime = strtolower( trim( $declared_mime ) );
		if ( ! isset( self::ANNOUNCEMENT_ALLOWED_TYPES[ $declared_mime ] ) ) {
			throw new RuntimeException( 'media-type-invalid' );
		}
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, self::ANNOUNCEMENT_ALLOWED_TYPES[ $declared_mime ]['extensions'], true ) ) {
			throw new RuntimeException( 'media-extension-invalid' );
		}
		$finfo    = new \finfo( FILEINFO_MIME_TYPE );
		$detected = strtolower( trim( (string) $finfo->buffer( $bytes ) ) );
		if ( ! in_array( $detected, self::ANNOUNCEMENT_ALLOWED_TYPES[ $declared_mime ]['detected'], true ) ) {
			throw new RuntimeException( 'media-signature-invalid' );
		}
		if ( ! self::matches_announcement_magic_bytes( $declared_mime, $bytes ) ) {
			throw new RuntimeException( 'media-signature-invalid' );
		}
		return array(
			'name' => $name,
			'mime' => $declared_mime,
		);
	}

	/**
	 * A notice file's name as the apps accept it: one line, without the control
	 * and direction characters they refuse, and at most
	 * MAX_ANNOUNCEMENT_FILE_NAME long. A longer name is cut before its extension.
	 *
	 * @param string $name Submitted or stored filename.
	 * @return string Clean name, or an empty string when nothing usable is left.
	 */
	private static function clean_announcement_file_name( string $name ): string {
		if ( ! mb_check_encoding( $name, 'UTF-8' ) ) {
			return '';
		}
		// Not basename(): it depends on the server's locale for names that start with a non-ASCII letter.
		$parts = explode( '/', str_replace( '\\', '/', $name ) );
		$name  = (string) end( $parts );
		$name  = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $name );
		$name  = trim( $name );
		$units = static fn( string $text ): int => intdiv( strlen( (string) mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ), 2 );
		if ( $units( $name ) <= self::MAX_ANNOUNCEMENT_FILE_NAME ) {
			return $name;
		}
		$dot       = strrpos( $name, '.' );
		$extension = false === $dot ? '' : substr( $name, $dot );
		if ( 1 !== preg_match( '/^\.[A-Za-z0-9]{1,8}$/D', $extension ) ) {
			return '';
		}
		$stem = substr( $name, 0, (int) $dot );
		$stem = mb_substr( $stem, 0, self::MAX_ANNOUNCEMENT_FILE_NAME, 'UTF-8' );
		while ( '' !== $stem && $units( $stem . $extension ) > self::MAX_ANNOUNCEMENT_FILE_NAME ) {
			$stem = mb_substr( $stem, 0, -1, 'UTF-8' );
		}
		return rtrim( $stem ) . $extension;
	}

	/**
	 * The name shown and downloaded for a stored notice file.
	 *
	 * @param string $name Stored filename.
	 * @param string $mime Validated canonical MIME type.
	 */
	private static function announcement_file_name( string $name, string $mime ): string {
		$clean = self::clean_announcement_file_name( $name );
		return '' !== $clean ? $clean : 'notice-file.' . ( self::ANNOUNCEMENT_ALLOWED_TYPES[ $mime ]['extensions'][0] ?? 'bin' );
	}

	/**
	 * Verify strict magic-byte headers for allowed Notice Board attachments.
	 *
	 * @param string $mime  Canonical MIME type.
	 * @param string $bytes Raw file bytes.
	 */
	private static function matches_announcement_magic_bytes( string $mime, string $bytes ): bool {
		return match ( $mime ) {
			'application/pdf' => str_starts_with( $bytes, '%PDF-' ) && str_contains( $bytes, '%%EOF' ),
			'image/jpeg'      => str_starts_with( $bytes, "\xFF\xD8\xFF" ),
			'image/png'       => str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ),
			'image/webp'      => strlen( $bytes ) >= 12 && str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ),
			default           => false,
		};
	}

	/**
	 * Return the AEAD context name for storage_ref_encrypted by owner type.
	 *
	 * @param string $owner_type Private-media owner type.
	 */
	private static function storage_ref_context( string $owner_type ): string {
		if ( self::OWNER_TYPE_MAINTENANCE_CARD === $owner_type ) {
			return 'maintenance_media.storage_ref';
		}
		return self::is_notice_file( $owner_type ) ? 'announcement_media.storage_ref' : 'talk_media.storage_ref';
	}

	/**
	 * Return the AEAD context name for metadata_encrypted by owner type.
	 *
	 * @param string $owner_type Private-media owner type.
	 */
	private static function metadata_context( string $owner_type ): string {
		if ( self::OWNER_TYPE_MAINTENANCE_CARD === $owner_type ) {
			return 'maintenance_media.metadata';
		}
		return self::is_notice_file( $owner_type ) ? 'announcement_media.metadata' : 'talk_media.metadata';
	}

	/**
	 * Whether a file belongs to a notice, on the notice board or waiting for approval.
	 *
	 * @param string $owner_type Private-media owner type.
	 */
	private static function is_notice_file( string $owner_type ): bool {
		return in_array( $owner_type, array( self::OWNER_TYPE_ANNOUNCEMENT, self::OWNER_TYPE_NOTICE_PROPOSAL ), true );
	}

	/**
	 * Resolve and verify the deterministic private storage root.
	 *
	 * @param bool $create Whether the per-site directory may be created.
	 * @return string Canonical private storage root.
	 * @throws RuntimeException When the per-site directory cannot be created.
	 * @throws RuntimeException When the root is not a writable real directory.
	 * @throws RuntimeException When restrictive permissions cannot be verified.
	 */
	private static function storage_root( bool $create ): string {
		$root = self::storage_root_candidate();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create one verified local private directory with exact owner-only mode; no credentialed WP_Filesystem transport is appropriate.
		if ( $create && ! is_dir( $root ) && ! @mkdir( $root, 0700, false ) && ! is_dir( $root ) ) {
			throw new RuntimeException( 'private-media-root-unavailable' );
		}
		$root_real = realpath( $root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local private storage must be checked directly; no WP_Filesystem credentials exist on public requests.
		if ( false === $root_real || ! is_dir( $root_real ) || is_link( $root ) || ! is_writable( $root_real ) ) {
			throw new RuntimeException( 'private-media-root-unsafe' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exact local owner-only mode is verified immediately below; warnings could disclose the private path.
		@chmod( $root_real, 0700 );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing warnings; permissions are checked and failure disables storage.
		$permissions = @fileperms( $root_real );
		if ( false === $permissions || 0 !== ( $permissions & 0077 ) ) {
			throw new RuntimeException( 'private-media-root-permissions-unsafe' );
		}
		return rtrim( str_replace( '\\', '/', $root_real ), '/' );
	}

	/**
	 * Return the validated deterministic site directory without creating it.
	 *
	 * @return string Deterministic per-site storage path.
	 * @throws RuntimeException When the configured base path is absent.
	 * @throws RuntimeException When the configured path grammar is invalid.
	 * @throws RuntimeException When the operator-created base is absent.
	 * @throws RuntimeException When the base is unsafe or unwritable.
	 * @throws RuntimeException When the persisted site identity is invalid.
	 */
	private static function storage_root_candidate(): string {
		if ( ! defined( 'CLM_PRIVATE_MEDIA_PATH' ) || ! is_string( CLM_PRIVATE_MEDIA_PATH ) || '' === trim( CLM_PRIVATE_MEDIA_PATH ) ) {
			throw new RuntimeException( 'private-media-path-required' );
		}
		// The operator creates the configured base directory. Avoid attempting
		// recursive creation with a sensitive server path that a PHP warning or
		// unrelated filesystem hook could disclose.
		$base = self::validate_private_base_directory( CLM_PRIVATE_MEDIA_PATH );
		self::assert_outside_web_roots( $base );

		$site_uuid = get_option( Installer::SITE_UUID_OPTION, '' );
		if ( ! is_string( $site_uuid ) || ! wp_is_uuid( $site_uuid ) ) {
			throw new RuntimeException( 'private-media-site-identity-invalid' );
		}
		// A routine invite/session key rotation must not strand persistent media.
		// Data-key rotation already requires an explicit media/data migration.
		$site   = strtolower( $site_uuid ) . '|' . get_current_blog_id();
		$suffix = substr( hash_hmac( 'sha256', $site, Crypto::data_subkey( 'private_media.storage_namespace' ) ), 0, 32 );
		return $base . '/clm-private-' . $suffix;
	}

	/**
	 * Validate POSIX ownership, mode, and ancestor replacement resistance.
	 *
	 * The configured base must be owned by the effective PHP user with mode
	 * 0700. Ancestors must be owned by that user or root and cannot be
	 * group/world writable unless the sticky bit protects their child entry.
	 *
	 * This intentionally parallels Import_Export's CLI-only migration-directory
	 * validator. Keeping the fixed public-request error codes here avoids coupling
	 * private upload availability to the CLI command service.
	 *
	 * @param string $input Configured private-media base directory.
	 * @return string Canonical trusted directory.
	 * @throws RuntimeException When local filesystem guarantees are unavailable.
	 */
	private static function validate_private_base_directory( string $input ): string {
		$normalized = rtrim( str_replace( '\\', '/', trim( $input ) ), '/' );
		if ( '' === $normalized || ! str_starts_with( $normalized, '/' ) || str_contains( $normalized, "\0" ) ) {
			throw new RuntimeException( 'private-media-path-invalid' );
		}
		if ( is_link( $normalized ) || ! function_exists( 'posix_geteuid' ) ) {
			throw new RuntimeException( 'private-media-base-posix-required' );
		}
		$directory = realpath( $normalized );
		// WP_Filesystem cannot provide the local POSIX guarantees required here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		if ( ! is_string( $directory ) || ! is_dir( $directory ) || ! is_writable( $directory ) ) {
			throw new RuntimeException( 'private-media-base-unavailable' );
		}

		$effective_user = posix_geteuid();
		$current        = $directory;
		$leaf           = true;
		while ( true ) {
			clearstatcache( true, $current );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A fixed error code replaces path-bearing filesystem warnings.
			$stat = @lstat( $current );
			if ( ! is_array( $stat ) || is_link( $current ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
				throw new RuntimeException( 'private-media-base-component-unsafe' );
			}
			self::assert_private_directory_component( $stat, $leaf, $effective_user );

			$parent = dirname( $current );
			if ( $parent === $current ) {
				break;
			}
			$current = $parent;
			$leaf    = false;
		}

		return rtrim( str_replace( '\\', '/', $directory ), '/' );
	}

	/**
	 * Validate one lstat result from the configured directory path.
	 *
	 * Kept separate so the ownership/mode policy can be regression tested even
	 * when the test process cannot create a genuinely foreign-owned directory.
	 *
	 * @param array<string|int,mixed> $stat           POSIX lstat result.
	 * @param bool                    $leaf           Whether this is the configured base.
	 * @param int                     $effective_user Effective PHP user identifier.
	 * @throws RuntimeException When ownership or permissions are unsafe.
	 */
	private static function assert_private_directory_component( array $stat, bool $leaf, int $effective_user ): void {
		$owner = (int) $stat['uid'];
		$mode  = (int) $stat['mode'];
		if ( ( $leaf && $owner !== $effective_user ) || ( ! $leaf && $owner !== $effective_user && 0 !== $owner ) ) {
			throw new RuntimeException( 'private-media-base-owner-unsafe' );
		}
		if ( $leaf && 0700 !== ( $mode & 0777 ) ) {
			throw new RuntimeException( 'private-media-base-permissions-unsafe' );
		}
		if ( ! $leaf && 0 !== ( $mode & 0022 ) && 0 === ( $mode & 01000 ) ) {
			throw new RuntimeException( 'private-media-base-ancestor-replaceable' );
		}
	}

	/**
	 * Require the configured private path to sit outside known web roots.
	 *
	 * @param string $candidate Canonical configured base directory.
	 * @throws RuntimeException When the candidate is inside a web root.
	 */
	private static function assert_outside_web_roots( string $candidate ): void {
		$candidate = rtrim( str_replace( '\\', '/', $candidate ), '/' ) . '/';
		$roots     = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = $_SERVER['DOCUMENT_ROOT'];
		}
		foreach ( $roots as $root ) {
			$real = realpath( (string) $root );
			if ( false === $real ) {
				continue;
			}
			$web_root = rtrim( str_replace( '\\', '/', $real ), '/' ) . '/';
			if ( str_starts_with( $candidate, $web_root ) ) {
				throw new RuntimeException( 'private-media-path-public' );
			}
		}
	}

	/**
	 * Resolve an allowlisted opaque storage reference below the verified root.
	 *
	 * @param string $ref  Opaque ciphertext filename.
	 * @param string $root Verified storage root.
	 * @return string Absolute ciphertext path.
	 * @throws RuntimeException When the storage reference grammar is invalid.
	 */
	private static function path_from_ref( string $ref, string $root ): string {
		if ( 1 !== preg_match( '/^[a-f0-9]{48}\.clmenc$/', $ref ) ) {
			throw new RuntimeException( 'media-storage-ref-invalid' );
		}
		return $root . '/' . $ref;
	}

	/**
	 * Atomically write ciphertext with owner-only permissions and durability checks.
	 *
	 * @param string $path       Final ciphertext path.
	 * @param string $ciphertext Authenticated encryption envelope.
	 * @throws RuntimeException When exclusive temporary-file creation fails.
	 * @throws RuntimeException When a ciphertext chunk cannot be written.
	 * @throws RuntimeException When buffered data cannot be flushed.
	 * @throws RuntimeException When supported durable synchronization fails.
	 * @throws Throwable When writing raises an unexpected throwable.
	 * @throws RuntimeException When atomic rename fails.
	 * @throws RuntimeException When owner-only permissions cannot be verified.
	 */
	private static function atomic_write( string $path, string $ciphertext ): void {
		$directory = dirname( $path );
		$temp      = $directory . '/.' . bin2hex( random_bytes( 24 ) ) . '.tmp';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive local create mode is required for race safety; warnings could disclose the private path.
		$handle = @fopen( $temp, 'x+b' );
		if ( false === $handle ) {
			throw new RuntimeException( 'media-file-create-failed' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exact owner-only local permissions are verified on the final file.
		@chmod( $temp, 0600 );
		$offset = 0;
		try {
			$length = strlen( $ciphertext );
			while ( $offset < $length ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bounded local ciphertext streaming is checked for exact progress on every chunk.
				$written = @fwrite( $handle, substr( $ciphertext, $offset, 1024 * 1024 ) );
				if ( false === $written || 0 === $written ) {
					throw new RuntimeException( 'media-file-write-failed' );
				}
				$offset += $written;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is converted to a fixed code without exposing the private path.
			if ( ! @fflush( $handle ) ) {
				throw new RuntimeException( 'media-file-flush-failed' );
			}
			// A host can switch fsync() off with disable_functions, which makes calling it a fatal error.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Durable local sync is checked and failure is converted to a fixed code.
			if ( function_exists( 'fsync' ) && ! @fsync( $handle ) ) {
				throw new RuntimeException( 'media-file-sync-failed' );
			}
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exact local handle opened above before verified cleanup.
			fclose( $handle );
			self::safe_unlink( $temp );
			throw $error;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exact local handle before the same-filesystem atomic rename.
		fclose( $handle );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic rename is required; failure is checked and the temp file is removed.
		if ( ! @rename( $temp, $path ) ) {
			self::safe_unlink( $temp );
			throw new RuntimeException( 'media-file-rename-failed' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exact owner-only local mode is verified immediately below.
		@chmod( $path, 0600 );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress path-bearing warnings; unsafe or unreadable permissions delete the file.
		$permissions = @fileperms( $path );
		if ( false === $permissions || 0 !== ( $permissions & 0077 ) ) {
			self::safe_unlink( $path );
			throw new RuntimeException( 'media-file-permissions-unsafe' );
		}
	}

	/**
	 * Decrypt and validate a media metadata object.
	 *
	 * @param array<string,mixed> $row Private-media database row.
	 * @return array<string,mixed> Decrypted metadata object.
	 * @throws RuntimeException When decrypted metadata is not an object.
	 */
	private static function decrypt_metadata( array $row ): array {
		$group_id   = null === $row['group_id'] ? null : (int) $row['group_id'];
		$owner_type = (string) ( $row['owner_type'] ?? self::OWNER_TYPE );
		$decoded    = json_decode(
			Crypto::decrypt( (string) $row['metadata_encrypted'], self::metadata_context( $owner_type ), (string) $row['id'], $group_id ),
			true,
			8,
			JSON_THROW_ON_ERROR
		);
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new RuntimeException( 'media-metadata-invalid' );
		}
		return $decoded;
	}

	/**
	 * Queue a tombstoned media row for deletion after SQL commit.
	 *
	 * @param array<string,mixed> $row Private-media database row.
	 */
	private static function queue_committed_delete( array $row ): void {
		if ( ! isset( $row['id'], $row['storage_ref_encrypted'] ) ) {
			return;
		}
		self::$delete_after_commit[] = array(
			'id'                    => (string) $row['id'],
			'owner_type'            => (string) ( $row['owner_type'] ?? self::OWNER_TYPE ),
			'group_id'              => null === ( $row['group_id'] ?? null ) ? null : (int) $row['group_id'],
			'storage_ref_encrypted' => (string) $row['storage_ref_encrypted'],
			'status'                => (string) ( $row['status'] ?? '' ),
		);
	}

	/**
	 * Delete one queued ciphertext, in the folder or the database, and then its tombstoned metadata.
	 *
	 * @param array{id:string,owner_type:string,group_id:?int,storage_ref_encrypted:string,status:string} $row Queued deletion row.
	 * @return bool Whether both ciphertext and metadata are now absent.
	 */
	private static function delete_row_file( array $row ): bool {
		try {
			// Versions before hard deletion retained this marker only after the
			// referenced ciphertext path was absent. Remove those legacy metadata
			// rows without requiring a now-unnecessary path/key round trip.
			if ( 'purged' === $row['status'] ) {
				self::hard_delete_tombstoned_metadata( $row['id'] );
				return true;
			}
			if ( self::is_in_database( $row ) ) {
				self::delete_parts( $row['id'] );
			} else {
				$ref = Crypto::decrypt( $row['storage_ref_encrypted'], self::storage_ref_context( $row['owner_type'] ), $row['id'], $row['group_id'] );
				self::unlink_ciphertext_verified( self::path_from_ref( $ref, self::storage_root( false ) ) );
			}
			self::hard_delete_tombstoned_metadata( $row['id'] );
			return true;
		} catch ( Throwable ) {
			self::defer_failed_delete( $row['id'] );
			try {
				self::audit( 'private_media.delete_failed', $row['id'], $row['group_id'], 'failure' );
			} catch ( Throwable $error ) {
				// File/metadata deletion failure remains the authoritative result.
				unset( $error );
			}
			return false;
		}
	}

	/**
	 * Move a failed tombstone to the end of the bounded retry window.
	 *
	 * This is deliberately best effort: the aggregate cleanup failure remains
	 * visible to cron health even if the retry timestamp cannot be persisted.
	 *
	 * @param string $id Private-media identifier.
	 */
	private static function defer_failed_delete( string $id ): void {
		global $wpdb;

		try {
			self::assert_id( $id );
			Db::clear_error();
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET updated_at = %s
					 WHERE id = %s
					   AND (deleted_at IS NOT NULL OR status = 'purged')
					   AND status IN ('replaced','deleted','rejected','cancelled','orphaned','purged')",
					Installer::table( 'private_media' ),
					current_time( 'mysql', true ),
					$id
				)
			);
			if ( false === $updated || Db::has_error() ) {
				return;
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Remove one ciphertext file and verify the path is absent.
	 *
	 * A missing file is accepted for idempotent crash recovery. Links and other
	 * unexpected filesystem objects fail closed and leave database metadata for
	 * bounded retention retry.
	 *
	 * @param string $path Verified ciphertext path.
	 * @throws RuntimeException When the path is a symbolic link.
	 * @throws RuntimeException When the path is an unexpected filesystem object.
	 * @throws RuntimeException When the ciphertext cannot be deleted.
	 * @throws RuntimeException When deletion cannot be verified.
	 */
	private static function unlink_ciphertext_verified( string $path ): void {
		clearstatcache( true, $path );
		if ( is_link( $path ) ) {
			throw new RuntimeException( 'media-delete-path-unsafe' );
		}
		if ( file_exists( $path ) && ! is_file( $path ) ) {
			throw new RuntimeException( 'media-delete-path-unsafe' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact local ciphertext deletion is verified and must not be redirected by filesystem filters.
		if ( is_file( $path ) && ! @unlink( $path ) ) {
			throw new RuntimeException( 'media-delete-failed' );
		}
		clearstatcache( true, $path );
		if ( file_exists( $path ) || is_link( $path ) ) {
			throw new RuntimeException( 'media-delete-unverified' );
		}
	}

	/**
	 * Hard-delete one tombstoned metadata row after verified ciphertext removal.
	 *
	 * The restrictive predicate prevents a stale queued operation from deleting
	 * an active or pending row. Zero affected rows is successful only when the
	 * row is already absent; otherwise it remains available for a later retry.
	 *
	 * @param string $id Private-media identifier.
	 * @throws RuntimeException When the restrictive deletion query fails.
	 * @throws RuntimeException When a retained row does not meet the predicate.
	 */
	private static function hard_delete_tombstoned_metadata( string $id ): void {
		global $wpdb;

		self::assert_id( $id );
		$table   = Installer::table( 'private_media' );
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE id = %s AND (deleted_at IS NOT NULL OR status = 'purged') AND status IN ('replaced','deleted','rejected','cancelled','orphaned','purged') LIMIT 1",
				$table,
				$id
			)
		);
		if ( 1 === $deleted ) {
			return;
		}
		if ( false === $deleted ) {
			throw new RuntimeException( 'media-metadata-delete-failed' );
		}

		$remaining = $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %s', $table, $id )
		);
		if ( '0' !== (string) $remaining ) {
			throw new RuntimeException( 'media-metadata-delete-refused' );
		}
	}

	/**
	 * Best-effort delete a known temporary or rollback file.
	 *
	 * @param string $path Locally generated private path.
	 */
	private static function safe_unlink( string $path ): void {
		if ( is_file( $path ) && ! is_link( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort cleanup of an exact locally generated private path; callers retain metadata for retry where needed.
			@unlink( $path );
		}
	}

	/**
	 * Check whether the current user owns the media's authoritative group scope.
	 *
	 * @param int|null $group_id Optional authoritative group scope.
	 * @return bool Whether the current user may access the media.
	 */
	private static function user_can_media_group( ?int $group_id ): bool {
		if ( null !== $group_id ) {
			return Access::user_can_group( $group_id, 'clm_manage_public_talks' );
		}
		// Public talks are congregation-wide in the current schema. Requiring at
		// least one authoritative group scope prevents an unscoped WP account
		// with an accidentally copied capability from downloading private media.
		return array() !== Access::current_user_groups();
	}

	/**
	 * Check whether a public talk may still accept public media.
	 *
	 * @param array<string,mixed> $talk Locked public-talk row.
	 * @return bool Whether the talk is invited/confirmed and not in the past.
	 */
	private static function talk_is_publicly_available( array $talk ): bool {
		$date   = (string) ( $talk['date'] ?? '' );
		$status = (string) ( $talk['status'] ?? '' );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		$errors = \DateTimeImmutable::getLastErrors();

		return in_array( $status, array( 'invited', 'confirmed' ), true )
			&& false !== $parsed
			&& $parsed->format( 'Y-m-d' ) === $date
			&& ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) )
			&& $date >= current_datetime()->format( 'Y-m-d' );
	}

	/** Return the configured PHP request-body byte limit. */
	private static function php_post_limit(): int {
		return self::ini_bytes( (string) ini_get( 'post_max_size' ), false );
	}

	/** Return a conservative estimate of currently available PHP memory. */
	private static function php_available_memory(): int {
		$limit = self::ini_bytes( (string) ini_get( 'memory_limit' ), true );
		return PHP_INT_MAX === $limit ? PHP_INT_MAX : max( 0, $limit - memory_get_usage( true ) );
	}

	/**
	 * Parse a PHP shorthand byte setting.
	 *
	 * @param string $configured          Raw INI value.
	 * @param bool   $minus_one_unlimited Whether -1 means unlimited.
	 * @return int Parsed bytes.
	 */
	private static function ini_bytes( string $configured, bool $minus_one_unlimited ): int {
		$value = trim( $configured );
		if ( '' === $value ) {
			return 0;
		}
		if ( $minus_one_unlimited && '-1' === $value ) {
			return PHP_INT_MAX;
		}
		$unit   = strtolower( substr( $value, -1 ) );
		$number = (float) $value;
		return match ( $unit ) {
			'g' => (int) ( $number * GB_IN_BYTES ),
			'm' => (int) ( $number * MB_IN_BYTES ),
			'k' => (int) ( $number * KB_IN_BYTES ),
			default => (int) $number,
		};
	}

	/**
	 * Compute a site-secret keyed fingerprint of plaintext media bytes.
	 *
	 * @param string $bytes Plaintext file bytes.
	 * @return string Lowercase fingerprint.
	 */
	private static function content_fingerprint( string $bytes ): string {
		$context = hash_init( 'sha256', HASH_HMAC, Crypto::data_subkey( 'private_media.content_fingerprint' ) );
		hash_update( $context, "talk-media-content\0" );
		hash_update( $context, $bytes );
		return hash_final( $context );
	}

	/**
	 * Produce a safe Unicode attachment filename.
	 *
	 * @param string $name Stored original filename.
	 * @param string $mime Validated canonical MIME type.
	 * @return string Safe attachment filename.
	 */
	private static function download_file_name( string $name, string $mime ): string {
		$name = basename( str_replace( '\\', '/', $name ) );
		$name = preg_replace( '/[\x00-\x1F\x7F]/u', '', $name ) ?? '';
		$name = preg_replace( '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name ) ?? '';
		if ( '' !== $name && strlen( $name ) <= 240 ) {
			return $name;
		}
		$extension = self::ALLOWED_TYPES[ $mime ]['extensions'][0] ?? 'bin';
		return 'talk-media.' . $extension;
	}

	/**
	 * Produce the conservative ASCII fallback attachment filename.
	 *
	 * @param string $name Unicode attachment filename.
	 * @return string ASCII fallback filename.
	 */
	private static function ascii_file_name( string $name ): string {
		$ascii = sanitize_file_name( remove_accents( $name ) );
		$ascii = str_replace( array( '"', '\\' ), '', $ascii );
		return '' !== $ascii ? $ascii : 'talk-media.bin';
	}

	/**
	 * Validate a bounded opaque identifier.
	 *
	 * @param string $value Identifier to validate.
	 * @throws RuntimeException When the identifier grammar is invalid.
	 */
	private static function assert_id( string $value ): void {
		if ( '' === $value || strlen( $value ) > 64 || 1 !== preg_match( '/^[A-Za-z0-9._:-]+$/', $value ) ) {
			throw new RuntimeException( 'media-id-invalid' );
		}
	}

	/**
	 * Require an input object to contain exactly the allowed keys.
	 *
	 * @param array<string,mixed> $input   Submitted object.
	 * @param array<int,string>   $allowed Exact allowed key list.
	 * @throws RuntimeException When submitted keys do not match the schema.
	 */
	private static function assert_exact_keys( array $input, array $allowed ): void {
		$actual = array_keys( $input );
		sort( $actual );
		sort( $allowed );
		if ( $actual !== $allowed ) {
			throw new RuntimeException( 'media-schema-invalid' );
		}
	}

	/**
	 * Strictly decode unpadded base64url transport data.
	 *
	 * @param string $value Encoded transport value.
	 * @return string|false Decoded bytes or false.
	 */
	private static function base64url_decode( string $value ): string|false {
		return Base64Url::decode( $value );
	}

	/**
	 * Best-effort erase a temporary secret and clear the reference.
	 *
	 * @param mixed $value Temporary secret variable.
	 */
	private static function forget( mixed &$value ): void {
		if ( is_string( $value ) && '' !== $value && function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $value );
		}
		$value = '';
	}

	/**
	 * Acquire the site-wide media quota and reconciliation mutex.
	 *
	 * @throws RuntimeException When the advisory lock is unavailable.
	 */
	private static function acquire_quota_lock(): void {
		if ( self::$quota_lock_held ) {
			return;
		}
		global $wpdb;
		try {
			$name     = self::quota_lock_name();
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is chained for internal diagnostics and is never rendered.
			throw new RuntimeException( 'media-quota-lock-unavailable', 0, $error );
		}
		if ( '1' !== (string) $acquired ) {
			throw new RuntimeException( 'media-quota-lock-unavailable' );
		}
		self::$quota_lock_held = true;
		self::$quota_lock_name = $name;
	}

	/** Release the site-wide media mutex when held by this worker. */
	private static function release_quota_lock(): void {
		if ( ! self::$quota_lock_held ) {
			return;
		}
		global $wpdb;
		$name                  = self::$quota_lock_name;
		self::$quota_lock_held = false;
		self::$quota_lock_name = null;
		if ( is_string( $name ) && '' !== $name ) {
			try {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'media_quota_lock_release', 'database_error' );
			}
		}
	}

	/** Return the bounded site-specific database advisory-lock name. */
	private static function quota_lock_name(): string {
		return Db::advisory_lock_name( 'clm_media_', 40, 'private-media-quota' );
	}

	/**
	 * Write a privacy-minimized private-media audit event.
	 *
	 * @param string   $action   Audit action.
	 * @param string   $id       Private-media identifier.
	 * @param int|null $group_id Optional authoritative group scope.
	 * @param string   $outcome  Audit outcome.
	 * @return bool Whether the audit row was inserted.
	 */
	private static function audit( string $action, string $id, ?int $group_id, string $outcome ): bool {
		return false !== Audit::log( $action, 'private_media', '' !== $id ? $id : null, $group_id, $outcome, array() );
	}
}

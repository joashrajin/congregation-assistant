<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Private_Media;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The files of the notice board, on the plugin's own tables and SQL
 * (SqliteWpdb): they are kept encrypted in the database, so they need no
 * private folder, and a notice with one needs no text.
 *
 * What the apps read and send is contracts/fixtures/mobile-notice-board-v1.json.
 */
final class NoticeFilesTest extends TestCase {
	private const SECRETARY = 993001;

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_uuid_counter', 'clm_test_options', 'clm_test_transients', 'clm_test_actions' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;
	/** @var array<string,mixed> */
	private array $before = array();
	private string $memory;

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->memory = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '-1' );
		$this->fixture                       = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-notice-board-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$this->db                            = new SqliteWpdb();
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['clm_test_uuid_counter']    = 1;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = self::SECRETARY;
		$caps                                = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::secretary_defaults() as $capability ) {
			$caps[ $capability ] = true;
		}
		$user                                         = new WP_User( self::SECRETARY, array( Capabilities::ROLE_SECRETARY ), $caps );
		$user->display_name                           = 'Sam Secretary';
		$GLOBALS['clm_test_users'][ self::SECRETARY ] = $user;
		$this->usePhone();
	}

	protected function tearDown(): void {
		ini_set( 'memory_limit', $this->memory );
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Private_Media::class, 'announcement_file_stored' ) )->setValue( null, false );
	}

	// ----- Kept in the database. -----

	public function test_a_large_file_is_stored_encrypted_in_pieces_and_comes_back_unchanged(): void {
		self::assertFalse( defined( 'CLM_PRIVATE_MEDIA_PATH' ), 'As on a host that shows the website no private folder.' );
		$bytes = $this->pdf( Private_Media::MAX_BYTES );
		$id    = $this->post( array( 'attachments' => array( $this->file( 'Kongress März.pdf', $bytes ) ) ) );
		$files = Private_Media::announcement_attachment_ids( array( $id ) );
		self::assertCount( 1, $files );

		$parts = $this->db->get_results( 'SELECT media_id, part, LENGTH(content) AS size FROM wp_clm_private_media_parts ORDER BY part' );
		self::assertSame( $files, array_values( array_unique( array_column( $parts, 'media_id' ) ) ) );
		self::assertSame( range( 0, count( $parts ) - 1 ), array_map( 'intval', array_column( $parts, 'part' ) ) );
		self::assertGreaterThan( 10, count( $parts ) );
		self::assertLessThanOrEqual( 1024 * 1024, max( array_map( 'intval', array_column( $parts, 'size' ) ) ), 'Small enough for any host.' );
		$stored = implode( '', $this->db->get_col( 'SELECT content FROM wp_clm_private_media_parts ORDER BY part' ) );
		self::assertStringNotContainsString( substr( base64_encode( $bytes ), 0, 24 ), $stored );
		self::assertStringNotContainsString( '%PDF', $stored );
		self::assertStringNotContainsString( 'Kongress', (string) json_encode( $this->db->get_results( 'SELECT * FROM wp_clm_private_media' ) ) );

		$read = Private_Media::read_announcement_attachment( $id, $files[0] );
		self::assertSame( hash( 'sha256', $bytes ), hash( 'sha256', $read['bytes'] ) );
		self::assertSame( array( 'Kongress März.pdf', 'application/pdf' ), array( $read['fileName'], $read['mimeType'] ) );
	}

	/** An open notice reads its pictures each time an app starts: the audit log has that once a day. */
	public function test_a_file_is_logged_once_a_day_for_each_account_and_address(): void {
		$id    = $this->post( array( 'attachments' => array( $this->file( 'One.pdf' ), $this->file( 'Two.pdf' ) ) ) );
		$files = Private_Media::announcement_attachment_ids( array( $id ) );
		$rows  = fn (): array => array_map(
			static fn ( array $row ): array => array( array_search( $row['object_id'], $files, true ), (int) $row['actor_user_id'] ),
			$this->db->get_results( "SELECT object_id, actor_user_id FROM wp_clm_audit_log WHERE action_name = 'private_media.announcement_download' AND object_type = 'private_media' AND outcome = 'success' ORDER BY id" )
		);
		$read  = static function ( int $file ) use ( $id, $files ): void {
			self::assertNotSame( '', Private_Media::read_announcement_attachment( $id, $files[ $file ] )['bytes'] );
		};
		$address = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
			$read( 0 );
			$read( 0 );
			$read( 1 );
			self::assertSame( array( array( 0, self::SECRETARY ), array( 1, self::SECRETARY ) ), $rows() );

			// A publisher's phone has no account, and is not named: those at one address share a row.
			$GLOBALS['clm_test_current_user_id'] = 0;
			$read( 0 );
			$read( 0 );
			$_SERVER['REMOTE_ADDR'] = '192.0.2.2';
			$read( 0 );
			$read( 0 );
			self::assertSame( array( array( 0, 0 ), array( 0, 0 ) ), array_slice( $rows(), 2 ) );

			$this->db->query( "UPDATE wp_clm_audit_log SET occurred_at = '" . gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) . "'" );
			$read( 0 );
			self::assertCount( 5, $rows(), 'The next day it is there again.' );
		} finally {
			if ( null === $address ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $address;
			}
		}
	}

	/** @return array<string,array{0:string}> A statement that damages what is stored. */
	public static function damage(): array {
		return array(
			'a piece is missing'   => array( 'DELETE FROM wp_clm_private_media_parts WHERE part = 1' ),
			'every piece is'       => array( 'DELETE FROM wp_clm_private_media_parts' ),
			'the order is another' => array( 'UPDATE wp_clm_private_media_parts SET part = 9 WHERE part = 0' ),
		);
	}

	#[DataProvider( 'damage' )]
	public function test_a_damaged_file_is_refused_and_never_shown_in_part( string $damage ): void {
		$id   = $this->post( array( 'attachments' => array( $this->file( 'Letter.pdf', $this->pdf( 900000 ) ) ) ) );
		$file = Private_Media::announcement_attachment_ids( array( $id ) )[0];
		$this->db->query( $damage );
		$this->expectException( RuntimeException::class );
		Private_Media::read_announcement_attachment( $id, $file );
	}

	public function test_a_file_that_cannot_be_written_posts_no_notice_and_leaves_nothing(): void {
		$this->db->failWritesTo = 'private_media_parts';
		$refused                = $this->refusal( fn () => $this->post( array( 'attachments' => array( $this->file() ) ) ) );
		self::assertSame( 500, $refused->status() );
		self::assertSame( array( 0, 0, 0 ), $this->counts(), 'Trying again must not post it twice.' );

		$this->db->failWritesTo = '';
		$this->post( array( 'attachments' => array( $this->file() ) ) );
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
	}

	public function test_removing_a_file_deletes_it_and_leaves_the_others(): void {
		$id           = $this->post( array( 'body' => 'Please read', 'attachments' => array( $this->file( 'One.pdf' ), $this->file( 'Two.pdf' ) ) ) );
		[ $one, $two ] = array_column( Mobile::messages( '1' )['messages'][0]['attachments'], 'id' );
		Mobile::delete_message_attachment( $id, $one );
		self::assertSame( array( $two ), $this->db->get_col( 'SELECT id FROM wp_clm_private_media' ) );
		self::assertSame( array( $two ), $this->db->get_col( 'SELECT DISTINCT media_id FROM wp_clm_private_media_parts' ) );
		self::assertSame( 'Two.pdf', Private_Media::read_announcement_attachment( $id, $two )['fileName'] );
		self::assertSame( 404, $this->refusal( fn () => Mobile::delete_message_attachment( $id, $one ) )->status() );
	}

	public function test_the_file_goes_with_its_notice_thirty_days_after_it_ended(): void {
		$old = $this->post( array( 'attachments' => array( $this->file() ) ) );
		$new = $this->post( array( 'attachments' => array( $this->file() ) ) );
		$this->db->update( 'wp_clm_announcements', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $old ) );
		$this->db->update( 'wp_clm_announcements', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS ) ), array( 'id' => $new ) );
		Announcements::purge_retention();
		self::assertSame( array( $new ), $this->db->get_col( 'SELECT id FROM wp_clm_announcements' ) );
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
		self::assertCount( 1, Private_Media::announcement_attachment_ids( array( $new ) ) );
	}

	public function test_the_daily_cleanup_finishes_a_deletion_that_failed(): void {
		$id   = $this->post( array( 'body' => 'Please read', 'attachments' => array( $this->file(), $this->file( 'Two.pdf' ) ) ) );
		$file = Private_Media::announcement_attachment_ids( array( $id ) )[0];

		$this->db->failWritesTo = 'private_media_parts';
		Mobile::delete_message_attachment( $id, $file );
		self::assertNotContains( $file, Private_Media::announcement_attachment_ids( array( $id ) ), 'It is gone from the board at once.' );
		self::assertSame( array( 1, 2, 2 ), $this->counts() );

		$this->db->failWritesTo = '';
		Private_Media::cleanup_orphans();
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
		self::assertNotContains( $file, $this->db->get_col( 'SELECT media_id FROM wp_clm_private_media_parts' ) );
		// A second time there is nothing to do, and a file in use stays.
		Private_Media::cleanup_orphans();
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
	}

	/** @return array<string,array{string}> */
	public static function lostConnections(): array {
		return array(
			'before the first piece'    => array( '/INSERT INTO wp_clm_private_media_parts /' ),
			'between two pieces'        => array( "/INSERT INTO wp_clm_private_media_parts [^)]+\) VALUES \('[^']+',1,/" ),
			'as the pieces are checked' => array( '/SUM\(LENGTH/' ),
		);
	}

	#[DataProvider( 'lostConnections' )]
	public function test_a_file_is_never_reported_as_saved_when_the_connection_dropped_on_the_way( string $at ): void {
		$id                         = $this->post( array( 'body' => 'Please read' ) );
		$this->db->dropConnectionAt = $at;
		$refused                    = $this->refusal( fn () => Mobile::upload_message_attachment( $id, $this->file( 'Letter.pdf', $this->pdf( 900000 ) ) + array( 'revision' => $this->revision( $id ) ) ) );
		self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
		self::assertSame( 500, $refused->status() );
		self::assertSame( array(), array_filter( Mobile::messages( '1' )['messages'][0]['attachments'], fn ( array $file ): bool => ! $this->opens( $id, $file['id'] ) ), 'No file is listed that cannot be opened.' );

		// What was saved on the new connection is cleaned up the same day.
		Private_Media::cleanup_orphans();
		self::assertSame( 0, $this->counts()[2] );
	}

	public function test_a_connection_that_drops_before_anything_of_the_file_is_saved_does_it_no_harm(): void {
		$id                         = $this->post( array( 'body' => 'Please read' ) );
		$this->db->dropConnectionAt = '/INSERT INTO wp_clm_private_media /';
		Mobile::upload_message_attachment( $id, $this->file( 'Letter.pdf', $this->pdf( 900000 ) ) + array( 'revision' => $this->revision( $id ) ) );
		self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
		self::assertTrue( $this->opens( $id, $this->fileCalled( $id, 'Letter.pdf' ) ) );
	}

	public function test_a_notice_is_never_reported_as_posted_when_the_connection_dropped_after_it(): void {
		$this->db->dropConnectionAt = '/INSERT INTO wp_clm_private_media /';
		$refused                    = $this->refusal( fn () => $this->post( array( 'attachments' => array( $this->file() ) ) ) );
		self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
		self::assertSame( 500, $refused->status() );
		self::assertSame( array(), Announcements::active() );

		// Posted again it is there once, and the file that was left goes the same day.
		$id = $this->post( array( 'attachments' => array( $this->file() ) ) );
		Announcements::purge_retention();
		Private_Media::cleanup_orphans();
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
		self::assertTrue( $this->opens( $id, $this->fileCalled( $id, 'Letter.pdf' ) ) );
	}

	public function test_pieces_of_files_that_are_not_known_are_cleaned_up(): void {
		$this->post( array( 'attachments' => array( $this->file() ) ) );
		$this->post( array( 'attachments' => array( $this->file( 'Letter.pdf', $this->pdf( 900000 ) ) ) ) );
		// A backup from before this table was put back.
		$this->db->query( 'DELETE FROM wp_clm_private_media WHERE byte_size > 800000' );
		self::assertSame( array( 2, 1, 2 ), $this->counts() );
		Private_Media::cleanup_orphans();
		self::assertSame( array( 2, 1, 1 ), $this->counts() );
		self::assertSame( $this->db->get_col( 'SELECT id FROM wp_clm_private_media' ), $this->db->get_col( 'SELECT media_id FROM wp_clm_private_media_parts' ) );
	}

	public function test_a_file_in_use_keeps_its_content_whatever_asks_to_delete_it(): void {
		$id   = $this->post( array( 'attachments' => array( $this->file() ) ) );
		$file = Private_Media::announcement_attachment_ids( array( $id ) )[0];
		( new ReflectionMethod( Private_Media::class, 'delete_parts' ) )->invoke( null, $file );
		self::assertSame( array( 1, 1, 1 ), $this->counts() );
	}

	public function test_uninstalling_needs_no_folder_when_every_file_is_in_the_database(): void {
		$this->post( array( 'attachments' => array( $this->file() ) ) );
		Private_Media::with_site_storage_lock( static fn () => Private_Media::purge_for_uninstall() );
		self::assertContains( 'wp_clm_private_media_parts', Installer::tables(), 'The rest goes with its table.' );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_private_media' ) );
	}

	#[RunInSeparateProcess]
	public function test_a_file_from_before_is_still_read_and_deleted_in_the_folder(): void {
		$base = (string) realpath( sys_get_temp_dir() ) . '/clm-notice-files-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( mkdir( $base, 0700 ) );
		define( 'CLM_PRIVATE_MEDIA_PATH', $base );
		$GLOBALS['clm_test_options'][ Installer::SITE_UUID_OPTION ] = '11111111-2222-4333-8444-555555555555';
		$path = '';
		$root = '';
		try {
			$id   = $this->post( array( 'body' => 'Please read', 'attachments' => array( $this->file( 'Old.pdf' ), $this->file( 'New.pdf' ) ) ) );
			$file = $this->fileCalled( $id, 'Old.pdf' );
			$new  = $this->fileCalled( $id, 'New.pdf' );
			// As a plugin before schema 1.0.90 stored it.
			$root = ( new ReflectionMethod( Private_Media::class, 'storage_root' ) )->invoke( null, true );
			$ref  = bin2hex( random_bytes( 24 ) ) . '.clmenc';
			$path = $root . '/' . $ref;
			file_put_contents( $path, implode( '', $this->db->get_col( "SELECT content FROM wp_clm_private_media_parts WHERE media_id = '{$file}' ORDER BY part" ) ) );
			$this->db->query( "DELETE FROM wp_clm_private_media_parts WHERE media_id = '{$file}'" );
			$this->db->update( 'wp_clm_private_media', array( 'storage_ref_encrypted' => Crypto::encrypt( $ref, 'announcement_media.storage_ref', $file, null ) ), array( 'id' => $file ) );

			self::assertSame( $this->pdf(), Private_Media::read_announcement_attachment( $id, $file )['bytes'] );
			self::assertSame( $this->pdf(), Private_Media::read_announcement_attachment( $id, $new )['bytes'] );
			touch( $path, time() - 3 * DAY_IN_SECONDS );
			Private_Media::cleanup_orphans();
			self::assertFileExists( $path, 'The cleanup knows that a notice still has it.' );

			Mobile::delete_message_attachment( $id, $file );
			self::assertFileDoesNotExist( $path );
			self::assertSame( array( $new ), $this->db->get_col( 'SELECT id FROM wp_clm_private_media' ) );
		} finally {
			foreach ( array_filter( array( $path, $root, $base ) ) as $left ) {
				if ( is_dir( $left ) ) {
					rmdir( $left );
				} elseif ( is_file( $left ) ) {
					unlink( $left );
				}
			}
		}
	}

	public function test_a_site_that_cannot_take_files_says_what_it_needs(): void {
		$GLOBALS['clm_test_ssl'] = false;
		$config                  = Private_Media::announcement_configuration();
		self::assertFalse( $config['enabled'] );
		self::assertSame( 'Files can’t be added until the site uses HTTPS. Notices without files work normally.', $config['message'] );
		$refused = $this->refusal( fn () => $this->post( array( 'attachments' => array( $this->file() ) ) ) );
		self::assertSame( array( 503, 'attachments_unavailable' ), array( $refused->status(), $refused->error_code() ) );
		self::assertSame( array( 0, 0, 0 ), $this->counts() );
		self::assertNotSame( '', $this->post( array( 'body' => 'Without a file' ) ) );
	}

	// ----- Only a title and a document. -----

	public function test_a_title_and_a_document_are_a_notice(): void {
		$rules   = $this->fixture['documentOnly'];
		$board   = Mobile::send_message( $rules['postRequest'], '1' );
		$message = $board['messages'][0];
		self::assertTrue( $board['textOptional'] );
		self::assertSame( '', $this->db->get_row( 'SELECT body FROM wp_clm_announcements' )['body'], 'Nobody wrote a text.' );
		self::assertEqualsCanonicalizing( array_keys( $rules['message'] ), array_keys( $message ) );
		foreach ( array( 'body', 'noText', 'title', 'category', 'isPinned', 'isStanding', 'audienceType', 'audienceGroupId', 'audienceLabel', 'mine', 'authorName' ) as $key ) {
			self::assertSame( $rules['message'][ $key ], $message[ $key ], $key );
		}
		self::assertSame( array( 'Announcements.pdf', 'application/pdf', 14 ), array( $message['attachments'][0]['fileName'], $message['attachments'][0]['mimeType'], $message['attachments'][0]['byteSize'] ) );

		// WordPress knows the notice as it is, and an app from before the notice board reads it too.
		self::assertSame( '', Announcements::active()[0]['body'] );
		self::assertSame( $rules['olderAppBody'], Mobile::messages()['messages'][0]['body'] );

		// Everybody who reads it is told that nobody wrote the text.
		$this->usePhone( 'participant' );
		$reader = Mobile::messages( '1' );
		self::assertArrayNotHasKey( 'textOptional', $reader );
		self::assertSame( array( $rules['message']['body'], true ), array( $reader['messages'][0]['body'], $reader['messages'][0]['noText'] ) );
	}

	public function test_files_stand_in_the_order_in_which_they_were_added_and_together_by_name(): void {
		$id = $this->post( array( 'attachments' => array_map( fn ( string $name ): array => $this->file( $name, $this->pdf( 100 ) . $name ), array( 'Page 10.pdf', 'page 2.pdf', 'Page 1.pdf' ) ) ) );
		$this->db->query( "UPDATE wp_clm_private_media SET created_at = '2030-01-10 09:00:00'" );
		$names = static fn (): array => array_column( Private_Media::list_announcement_attachments( array( $id ) )[ $id ], 'fileName' );
		self::assertSame( array( 'Page 1.pdf', 'page 2.pdf', 'Page 10.pdf' ), $names() );
		$this->db->query( "UPDATE wp_clm_private_media SET created_at = '2030-01-11 09:00:00' WHERE id = '{$this->fileCalled( $id, 'Page 1.pdf' )}'" );
		self::assertSame( array( 'page 2.pdf', 'Page 10.pdf', 'Page 1.pdf' ), $names() );
	}

	public function test_a_picture_says_how_large_it_is_drawn_and_a_document_does_not(): void {
		$picture = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWM4o8RwRokBApgYkAAAK6IB34smHMAAAAAASUVORK5CYII=', true );
		$this->post( array( 'attachments' => array( $this->file( 'Letter.pdf' ), array( 'mimeType' => 'image/png' ) + $this->file( 'Plan.png', $picture ) ) ) );
		[ $letter, $plan ] = Mobile::messages( '1' )['messages'][0]['attachments'];
		self::assertSame( array( 'id', 'fileName', 'mimeType', 'byteSize' ), array_keys( $letter ) );
		self::assertSame( array( 'fileName' => 'Plan.png', 'mimeType' => 'image/png', 'byteSize' => strlen( $picture ), 'width' => 4, 'height' => 2 ), array_diff_key( $plan, array( 'id' => 0 ) ) );
		self::assertSame( array_keys( $this->fixture['picture']['attachment'] ), array_keys( $plan ) );
	}

	public function test_a_notice_with_a_text_says_nothing_about_it(): void {
		$this->post( array( 'body' => 'Please read', 'attachments' => array( $this->file() ) ) );
		self::assertArrayNotHasKey( 'noText', Mobile::messages( '1' )['messages'][0] );
	}

	public function test_a_notice_needs_a_text_or_a_document(): void {
		foreach ( array( '', "  \n " ) as $body ) {
			$refused = $this->refusal( fn () => Announcements::send( $GLOBALS['clm_test_users'][ self::SECRETARY ], $body, array( 'title' => 'Letter' ) ) );
			self::assertSame( $this->fixture['documentOnly']['noTextAndNoFile'], array( 'status' => $refused->status(), 'code' => 'clm_' . $refused->error_code() ) );
		}
		self::assertSame( array( 0, 0, 0 ), $this->counts() );

		// Without a file, these are somebody's own words.
		$this->post( array( 'body' => Announcements::FILE_ONLY_TEXT ) );
		self::assertSame( Announcements::FILE_ONLY_TEXT, Announcements::active()[0]['body'] );
		self::assertArrayNotHasKey( 'noText', Mobile::messages( '1' )['messages'][0] );
		// The apps send the whole notice with a new title.
		$this->change( Announcements::active()[0]['id'], array( 'title' => 'Letter for January', 'body' => Announcements::FILE_ONLY_TEXT ) );
		self::assertSame( array( 'Letter for January' => Announcements::FILE_ONLY_TEXT ), array_column( Announcements::active(), 'body', 'title' ) );
	}

	public function test_the_text_can_be_taken_away_while_there_is_a_document(): void {
		$id = $this->post( array( 'body' => 'Please read' ) );
		self::assertSame( 'message_required', $this->refusal( fn () => $this->change( $id, array( 'body' => '' ) ) )->error_code() );
		Mobile::upload_message_attachment( $id, $this->file() + array( 'revision' => $this->revision( $id ) ) );
		$this->change( $id, array( 'body' => '' ) );
		self::assertSame( array( 'Letter' => '' ), array_column( Announcements::active(), 'body', 'title' ) );

		// An app from before sends back what it was given, with a new title.
		$this->change( $id, array( 'title' => 'Letter for January', 'body' => Mobile::messages( '1' )['messages'][0]['body'] ) );
		self::assertSame( array( 'Letter for January' => '' ), array_column( Announcements::active(), 'body', 'title' ) );
	}

	public function test_the_only_file_of_a_notice_without_text_stays_until_there_is_another(): void {
		$id    = $this->post( array( 'attachments' => array( $this->file( 'Old.pdf' ) ) ) );
		$old   = $this->fileCalled( $id, 'Old.pdf' );
		$rule  = $this->fixture['documentOnly']['lastFile'];
		$first = $this->refusal( fn () => Mobile::delete_message_attachment( $id, $old ) );
		self::assertSame( array( $rule['status'], $rule['code'] ), array( $first->status(), 'clm_' . $first->error_code() ) );
		self::assertSame( array( 1, 1, 1 ), $this->counts() );

		Mobile::upload_message_attachment( $id, $this->file( 'New.pdf' ) + array( 'revision' => $this->revision( $id ) ) );
		Mobile::delete_message_attachment( $id, $old );
		self::assertSame( array( 'New.pdf' ), array_column( Mobile::messages( '1' )['messages'][0]['attachments'], 'fileName' ) );

		$this->change( $id, array( 'body' => 'It was read at the meeting.' ) );
		Mobile::delete_message_attachment( $id, $this->fileCalled( $id, 'New.pdf' ) );
		self::assertSame( array( 1, 0, 0 ), $this->counts() );
	}

	/** @param array<string,mixed> $fields */
	private function post( array $fields ): string {
		return Announcements::send( $GLOBALS['clm_test_users'][ self::SECRETARY ], $fields['body'] ?? '', $fields + array( 'title' => 'Letter', 'requireTitle' => true ) );
	}

	/** @param array<string,mixed> $fields */
	private function change( string $id, array $fields ): void {
		Mobile::update_message( $id, $fields + array( 'revision' => $this->revision( $id ) ), '1' );
	}

	private function opens( string $id, string $file ): bool {
		try {
			return '' !== Private_Media::read_announcement_attachment( $id, $file )['bytes'];
		} catch ( RuntimeException ) {
			return false;
		}
	}

	private function revision( string $id ): string {
		return array_column( Announcements::active(), 'revision', 'id' )[ $id ];
	}

	private function fileCalled( string $id, string $name ): string {
		return array_column( Private_Media::list_announcement_attachments( array( $id ) )[ $id ], 'id', 'fileName' )[ $name ];
	}

	/** @return array{0:int,1:int,2:int} Notices, files, and files whose content is stored. */
	private function counts(): array {
		return array_map(
			fn ( string $count ): int => (int) $this->db->get_var( $count ),
			array( 'SELECT COUNT(*) FROM wp_clm_announcements', 'SELECT COUNT(*) FROM wp_clm_private_media', 'SELECT COUNT(DISTINCT media_id) FROM wp_clm_private_media_parts' )
		);
	}

	private function pdf( int $size = 0 ): string {
		$start = "%PDF-1.7\n1 0 obj\n<< >>\nendobj\n";
		$end   = "\n%%EOF";
		$fill  = max( 0, $size - strlen( $start . $end ) );
		return $start . substr( str_repeat( hash( 'sha512', 'page', true ), intdiv( $fill, 64 ) + 1 ), 0, $fill ) . $end;
	}

	/** @return array{fileName:string,mimeType:string,contentBase64:string} */
	private function file( string $name = 'Letter.pdf', ?string $bytes = null ): array {
		return array( 'fileName' => $name, 'mimeType' => 'application/pdf', 'contentBase64' => base64_encode( $bytes ?? $this->pdf() ) );
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	private function usePhone( string $mode = 'admin' ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array( 'id' => 'phone-' . $mode, 'mode' => $mode, 'participant_id' => null, 'wp_user_id' => 'admin' === $mode ? self::SECRETARY : null )
		);
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}
}

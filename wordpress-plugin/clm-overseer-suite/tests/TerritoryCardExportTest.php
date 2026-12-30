<?php

declare(strict_types=1);

use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Territory_Card_Export;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class TerritoryCardSelectionWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $stored_ids = array();
	/** @var list<mixed> */
	public array $prepared_args = array();
	public string $prepared_query = '';

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_query = $query;
		$this->prepared_args = $args;
		return $query;
	}

	/** @return list<string> */
	public function get_col( string $query ): array {
		unset( $query );
		return $this->stored_ids;
	}
}

final class TerritoryCardExportTest extends TestCase {
	/** The request-bound selection is sorted and rejects ambiguous lists. */
	public function test_export_selection_is_canonical_and_bounded(): void {
		$method = new ReflectionMethod( Exports::class, 'canonical_territory_ids' );

		self::assertSame( array( 'territory-a', 'territory-b' ), $method->invoke( null, array( 'territory-b', 'territory-a' ) ) );
		self::assertInstanceOf( WP_Error::class, $method->invoke( null, array( 'territory-a', 'territory-a' ) ) );
		$too_many = $method->invoke( null, array_fill( 0, Territory_Card_Export::MAX_CARDS + 1, 'territory-a' ) );
		self::assertInstanceOf( WP_Error::class, $too_many );
		self::assertStringContainsString( (string) Territory_Card_Export::MAX_CARDS, $too_many->get_error_message() );
		self::assertInstanceOf( WP_Error::class, $method->invoke( null, array( '../territory-a' ) ) );
	}

	/** A nonce authorized for one canonical selection cannot authorize another. */
	public function test_nonce_action_binds_the_exact_territory_selection(): void {
		$method = new ReflectionMethod( Exports::class, 'nonce_action' );
		$base   = array(
			'type'          => 'territory-cards-pdf',
			'definition'    => array( 'dataset' => 'territory-cards' ),
			'group_id'      => 7,
			'month'         => null,
			'year'          => null,
			'territory_ids' => array( 'territory-a' ),
		);
		$changed = $base;
		$changed['territory_ids'] = array( 'territory-a', 'territory-b' );

		self::assertNotSame( $method->invoke( null, $base ), $method->invoke( null, $changed ) );
		self::assertStringNotContainsString( 'territory-a', $method->invoke( null, $base ) );
	}

	/** Group and congregation scopes cannot share a request-bound nonce. */
	public function test_nonce_action_binds_an_unambiguous_scope(): void {
		$method = new ReflectionMethod( Exports::class, 'nonce_action' );
		$group  = array(
			'type'          => 'territory-cards-pdf',
			'definition'    => array( 'dataset' => 'territory-cards' ),
			'group_id'      => 7,
			'month'         => null,
			'year'          => null,
			'territory_ids' => array( 'territory-a' ),
		);
		$congregation = $group;
		$congregation['group_id'] = null;

		self::assertStringContainsString( ':group:7:', $method->invoke( null, $group ) );
		self::assertStringContainsString( ':congregation:', $method->invoke( null, $congregation ) );
		self::assertNotSame( $method->invoke( null, $group ), $method->invoke( null, $congregation ) );
	}

	/** Responsible-group batches cannot share a nonce with the same numbered static scope. */
	public function test_nonce_action_binds_the_responsible_group_batch_scope(): void {
		$method = new ReflectionMethod( Exports::class, 'nonce_action' );
		$static = array(
			'type'                => 'territory-cards-pdf',
			'definition'          => array( 'dataset' => 'territory-cards' ),
			'group_id'            => 7,
			'allocation_group_id' => null,
			'month'               => null,
			'year'                => null,
			'territory_ids'       => array( 'territory-a' ),
		);
		$allocation = $static;
		$allocation['allocation_group_id'] = 7;
		$other = $allocation;
		$other['group_id'] = 8;
		$other['allocation_group_id'] = 8;

		self::assertStringContainsString( ':group:7:', $method->invoke( null, $static ) );
		self::assertStringContainsString( ':allocation-group:7:', $method->invoke( null, $allocation ) );
		self::assertNotSame( $method->invoke( null, $static ), $method->invoke( null, $allocation ) );
		self::assertNotSame( $method->invoke( null, $allocation ), $method->invoke( null, $other ) );
	}

	/** An all-card nonce cannot be reused for a single congregation-scope card. */
	public function test_nonce_action_binds_the_explicit_congregation_batch_scope(): void {
		$method = new ReflectionMethod( Exports::class, 'nonce_action' );
		$single = array(
			'type'                => 'territory-cards-pdf',
			'definition'          => array( 'dataset' => 'territory-cards' ),
			'group_id'            => null,
			'allocation_group_id' => null,
			'congregation_batch'  => false,
			'month'               => null,
			'year'                => null,
			'territory_ids'       => array( 'territory-a' ),
		);
		$batch = $single;
		$batch['congregation_batch'] = true;

		self::assertStringContainsString( ':congregation:', $method->invoke( null, $single ) );
		self::assertStringContainsString( ':congregation-batch:', $method->invoke( null, $batch ) );
		self::assertNotSame( $method->invoke( null, $single ), $method->invoke( null, $batch ) );
	}

	/** Group authorization requires an exact, case-sensitive selected-ID set. */
	public function test_selection_authorization_rechecks_exact_group_membership(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db             = new TerritoryCardSelectionWpdb();
			$db->stored_ids = array( 'territory-a', 'territory-b' );
			$GLOBALS['wpdb'] = $db;
			$method         = new ReflectionMethod( Exports::class, 'territory_selection_is_authorized' );

			self::assertTrue( $method->invoke( null, 7, array( 'territory-a', 'territory-b' ) ) );
			self::assertStringContainsString( 'LIMIT %d', $db->prepared_query );
			self::assertSame( array( 'wp_clm_territories', 7, 'territory-a', 'territory-b', Territory_Card_Export::MAX_CARDS + 1 ), $db->prepared_args );

			$db->stored_ids = array( 'Territory-a', 'territory-b' );
			self::assertFalse( $method->invoke( null, 7, array( 'territory-a', 'territory-b' ) ) );
			$db->stored_ids = array( 'territory-a' );
			self::assertFalse( $method->invoke( null, 7, array( 'territory-a', 'territory-b' ) ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** Congregation scope permits a bounded static-card selection regardless of current allocation. */
	public function test_selection_authorization_accepts_a_bounded_congregation_card_batch(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db             = new TerritoryCardSelectionWpdb();
			$db->stored_ids = array( 'territory-special' );
			$GLOBALS['wpdb'] = $db;
			$method         = new ReflectionMethod( Exports::class, 'territory_selection_is_authorized' );

			self::assertTrue( $method->invoke( null, null, array( 'territory-special' ) ) );
			self::assertStringContainsString( 'group_id IS NULL', $db->prepared_query );
			self::assertStringNotContainsString( 'allocation_type', $db->prepared_query );
			self::assertStringContainsString( 'LIMIT %d', $db->prepared_query );
			self::assertSame( array( 'wp_clm_territories', 'territory-special', Territory_Card_Export::MAX_CARDS + 1 ), $db->prepared_args );

			$db->stored_ids = array( 'territory-other', 'territory-special' );
			self::assertTrue( $method->invoke( null, null, array( 'territory-other', 'territory-special' ) ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** The all-card selector must equal the complete active, non-exception set. */
	public function test_all_card_selection_authorization_is_active_and_scope_bounded(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db             = new TerritoryCardSelectionWpdb();
			$db->stored_ids = array( 'territory-a', 'territory-b' );
			$GLOBALS['wpdb'] = $db;
			$method         = new ReflectionMethod( Exports::class, 'territory_congregation_selection_is_authorized' );

			self::assertTrue( $method->invoke( null, array( 'territory-a', 'territory-b' ) ) );
			self::assertStringContainsString( "status = 'active'", $db->prepared_query );
			self::assertStringContainsString( 'is_exception = 0', $db->prepared_query );
			self::assertStringNotContainsString( 'id IN', $db->prepared_query );
			self::assertStringContainsString( 'ORDER BY BINARY id', $db->prepared_query );
			self::assertStringContainsString( 'LIMIT %d', $db->prepared_query );
			self::assertSame( array( 'wp_clm_territories', Territory_Card_Export::MAX_CARDS + 1 ), $db->prepared_args );

			$db->stored_ids = array( 'territory-a' );
			self::assertFalse( $method->invoke( null, array( 'territory-a', 'territory-b' ) ) );
			self::assertFalse( $method->invoke( null, array() ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** Responsible-group selection is exact, active, non-exception, and allocation-bound. */
	public function test_responsible_group_selection_authorization_is_allocation_bound(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db             = new TerritoryCardSelectionWpdb();
			$db->stored_ids = array( 'territory-a', 'territory-b' );
			$GLOBALS['wpdb'] = $db;
			$method         = new ReflectionMethod( Exports::class, 'territory_allocation_selection_is_authorized' );

			self::assertTrue( $method->invoke( null, 5, array( 'territory-a', 'territory-b' ) ) );
			self::assertStringContainsString( "status = 'active'", $db->prepared_query );
			self::assertStringContainsString( 'is_exception = 0', $db->prepared_query );
			self::assertStringContainsString( "allocation_type = 'service_group'", $db->prepared_query );
			self::assertStringContainsString( 'allocation_group_id = %d', $db->prepared_query );
			self::assertStringContainsString( 'ORDER BY BINARY id', $db->prepared_query );
			self::assertStringContainsString( 'LIMIT %d', $db->prepared_query );
			self::assertSame( array( 'wp_clm_territories', 5, 'territory-a', 'territory-b', Territory_Card_Export::MAX_CARDS + 1 ), $db->prepared_args );

			$db->stored_ids = array( 'Territory-a', 'territory-b' );
			self::assertFalse( $method->invoke( null, 5, array( 'territory-a', 'territory-b' ) ) );
			self::assertFalse( $method->invoke( null, 0, array( 'territory-a' ) ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** The renderer independently retains the bounded congregation-card selection. */
	public function test_renderer_selection_allows_a_congregation_card_batch(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'validated_ids' );

		self::assertSame(
			array( 'territory-a', 'territory-b' ),
			$method->invoke( null, null, array( 'territory-a', 'territory-b' ) )
		);
		$too_many = array_map(
			static fn( int $index ): string => 'territory-' . $index,
			range( 1, Territory_Card_Export::MAX_CARDS + 1 )
		);
		$this->expectException( RuntimeException::class );
		$method->invoke( null, null, $too_many );
	}

	/** Batch filenames identify the responsible group, independent of card storage. */
	public function test_responsible_group_batch_filename_uses_allocation_target(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'allocation_filename' );

		self::assertSame( 'territory-map-cards-group-5.pdf', $method->invoke( null, 5 ) );
	}

	/** Individual download names append a bounded, filesystem-safe locality slug. */
	public function test_single_card_filename_appends_a_safe_locality(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'single_filename' );

		self::assertSame(
			'territory-map-card-22-ardley-north.pdf',
			$method->invoke( null, array( 'number' => 22, 'locality' => 'Ardley North' ) )
		);
		self::assertSame(
			'territory-map-card-7-st-mary-s-north.pdf',
			$method->invoke( null, array( 'number' => 7, 'locality' => "St. Mary's / North" ) )
		);
		self::assertSame(
			'territory-map-card-3.pdf',
			$method->invoke( null, array( 'number' => 3, 'locality' => ' / ' ) )
		);
		$long = $method->invoke( null, array( 'number' => 4, 'locality' => str_repeat( 'Long locality ', 20 ) ) );
		self::assertIsString( $long );
		self::assertLessThanOrEqual( 105, strlen( $long ) );
		self::assertMatchesRegularExpression( '/^territory-map-card-4-[a-z0-9-]+\.pdf$/', $long );
	}

	/** Printed cards use territory-number order even when canonical IDs differ. */
	public function test_cards_are_sorted_by_number_then_id(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'sort_cards' );
		$seven_z = $this->card( 7, 'Seven Z', array(), array() );
		$seven_z['territoryId'] = 'territory-z';
		$seven_a = $this->card( 7, 'Seven A', array(), array() );
		$seven_a['territoryId'] = 'territory-a';
		$cards  = array(
			$this->card( 12, 'Twelve', array(), array() ),
			$seven_z,
			$this->card( 2, 'Two', array(), array() ),
			$seven_a,
		);
		$sorted = $method->invoke( null, $cards );

		self::assertSame( array( 2, 7, 7, 12 ), array_column( $sorted, 'number' ) );
		self::assertSame( array( 'territory-2', 'territory-a', 'territory-z', 'territory-12' ), array_column( $sorted, 'territoryId' ) );
	}

	/** PDF markup keeps all fixed wording, escapes labels, and embeds no remote resource. */
	public function test_pdf_markup_is_self_contained_and_uses_fixed_card_copy(): void {
		$html = $this->pdf_html(
			array(
				$this->card( 1, '<script>alert(1)</script>', $this->boundary(), $this->roads(), '2030-01-02T03:04:05Z' ),
			)
		);

		self::assertStringContainsString( '<div class="title">Territory Map Card</div>', $html );
		self::assertStringContainsString( '<span class="meta-label">Locality:</span> <strong>', $html );
		self::assertStringContainsString( '<span class="meta-label">Captured:</span> <strong>2 January 2030</strong>', $html );
		self::assertStringContainsString( '<span class="meta-label">Terr. No.:</span> <strong>1</strong>', $html );
		self::assertStringContainsString( '.details{border-collapse:collapse;width:276mm;height:10mm;margin:0 auto 2mm;table-layout:fixed}', $html );
		self::assertStringContainsString( '.locality,.territory-number{width:36%}', $html );
		self::assertStringContainsString( '.locality{text-align:left}.captured{width:28%;text-align:center}.territory-number{text-align:right}', $html );
		self::assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( 'Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright', $html );
		self::assertStringContainsString( 'Please keep this card in the envelope. Do not soil, mark, or bend it. Each time the territory is covered, please inform the brother who cares for the territory files.', $html );
		self::assertStringContainsString( '>S-12<', $html );
		self::assertStringContainsString( 'data:image/svg+xml;base64,', $html );
		$svg_method = new ReflectionMethod( Territory_Card_Export::class, 'geometry_svg' );
		$svg        = $svg_method->invoke( null, $this->card( 1, 'Locality', $this->boundary(), $this->roads() ) );
		self::assertIsString( $svg );
		self::assertStringContainsString( '<polygon ', $svg );
		self::assertStringContainsString( '<polyline ', $svg );
		self::assertStringContainsString( 'stroke="#15803d" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"', $svg );
		self::assertStringNotContainsString( 'stroke-dasharray=', $svg );
		self::assertStringNotContainsString( 'stroke-opacity=', $svg );
		self::assertStringNotContainsString( '#bd3b22', $svg );
		self::assertStringNotContainsString( 'src="http', $html );
		self::assertStringNotContainsString( 'href=', $html );
		self::assertStringNotContainsString( 'url(', $html );
	}

	/** Only the title says that a card is not house-to-house: the rest of the printed card stays the same. */
	public function test_only_a_special_type_is_printed_and_only_in_the_title(): void {
		$locality = 'Riverton Industrial Park, Old Main Road from the railway bridge to the reservoir and back along the river';
		$printed  = fn( string $type ): string => $this->pdf_html( array( $this->card( 14, $locality, $this->boundary(), $this->roads(), null, null, $type ) ) );
		$ordinary = $printed( 'house_to_house' );

		self::assertStringContainsString( '<div class="title">Territory Map Card</div>', $ordinary );
		self::assertStringNotContainsStringIgnoringCase( 'house-to-house', $ordinary );
		self::assertSame( $ordinary, str_replace( ' – Business', '', $printed( 'business' ) ) );
		self::assertSame( $ordinary, str_replace( ' – Letter writing', '', $printed( 'letter_writing' ) ) );
		self::assertStringContainsString( '<div class="title">Territory Map Card – Business</div>', $printed( 'business' ) );
		self::assertStringContainsString( $locality, $ordinary );
	}

	/** A missing saved image remains printable using a safe current-geometry notice. */
	public function test_pdf_markup_has_a_safe_empty_geometry_fallback(): void {
		$html = $this->pdf_html( array( $this->card( 2, 'Locality', array(), array() ) ) );
		$method = new ReflectionMethod( Territory_Card_Export::class, 'geometry_svg' );
		$svg    = $method->invoke( null, $this->card( 2, 'Locality', array(), array() ) );

		self::assertStringContainsString( 'data:image/svg+xml;base64,', $html );
		self::assertIsString( $svg );
		self::assertStringContainsString( 'No saved map available', $svg );
		self::assertStringContainsString( 'save its map card before exporting', $svg );
		self::assertStringNotContainsString( 'Captured:', $html );
	}

	/** Capture timestamps accept only the canonical export-source contract. */
	public function test_capture_date_requires_canonical_rfc3339_utc(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'captured_at' );

		self::assertNull( $method->invoke( null, null ) );
		self::assertSame( '2030-01-02T03:04:05Z', $method->invoke( null, '2030-01-02T03:04:05Z' ) );

		foreach ( array( '', '2030-01-02 03:04:05', '2030-01-02T03:04:05+00:00', '2030-02-30T03:04:05Z', 20300102 ) as $invalid ) {
			try {
				$method->invoke( null, $invalid );
				self::fail( 'A non-canonical capture timestamp was accepted.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'A saved territory map capture date is invalid.', $exception->getMessage() );
			}
		}
	}

	/** Aggregate size failures name the card that crosses the limit before rendering. */
	public function test_image_budget_reports_the_offending_territory(): void {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'add_image_bytes' );

		self::assertSame( 25165824, $method->invoke( null, 25165823, 1, 12, 'territory-12' ) );
		try {
			$method->invoke( null, 25165824, 1, 13, 'territory-13' );
			self::fail( 'An aggregate image budget overflow was accepted.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'territory 13 (territory-13)', $exception->getMessage() );
			self::assertStringContainsString( '24 MiB', $exception->getMessage() );
			self::assertStringContainsString( 'smaller selection', $exception->getMessage() );
		}

		try {
			$method->invoke( null, 0, 2000001, 14, 'territory-14' );
			self::fail( 'An oversized individual image was accepted.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'territory 14 (territory-14)', $exception->getMessage() );
			self::assertStringContainsString( '2 MB per-card limit', $exception->getMessage() );
		}
	}

	/** Dompdf produces exactly one landscape A4 page per selected territory. */
	public function test_pdf_has_one_landscape_a4_page_per_card(): void {
		$cards = array(
			$this->card( 1, 'North', $this->boundary(), $this->roads(), '2030-01-02T03:04:05Z' ),
			$this->card( 2, 'South', array(), array() ),
		);
		$method = new ReflectionMethod( Territory_Card_Export::class, 'pdf' );
		$bytes  = $method->invoke( null, $cards );

		self::assertIsString( $bytes );
		self::assertStringStartsWith( '%PDF-', $bytes );
		self::assertMatchesRegularExpression( '/\/MediaBox \[0(?:\.0+)? 0(?:\.0+)? 841\.89\d* 595\.28\d*\]/', $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 2, $pdf->getPages() );
		$text = $pdf->getText();
		self::assertStringContainsString( 'North', $text );
		self::assertStringContainsString( 'South', $text );
		self::assertStringContainsString( 'Captured: 2 January 2030', $text );
		self::assertSame( 1, substr_count( $text, 'Captured:' ) );
		self::assertSame( 2, substr_count( $text, 'S-12' ) );
	}

	/** A mixed batch embeds saved JPEGs directly and retains the geometry fallback for unsaved cards. */
	public function test_pdf_mixed_batch_uses_saved_jpeg_and_geometry_fallback(): void {
		$jpeg  = $this->jpeg( 16, 8 );
		$cards = array(
			$this->card( 1, 'Saved', array(), array(), '2030-01-02T03:04:05Z', $jpeg ),
			$this->card( 2, 'Fallback', $this->boundary(), $this->roads() ),
		);
		$html  = $this->pdf_html( $cards );

		self::assertSame( 1, substr_count( $html, 'src="data:image/jpeg;base64,' ) );
		self::assertSame( 1, substr_count( $html, 'src="data:image/svg+xml;base64,' ) );
		self::assertSame( 1, substr_count( $html, '<div class="attribution">' ) );
		self::assertStringContainsString( 'src="data:image/jpeg;base64,' . base64_encode( $jpeg ) . '"', $html );
		$saved_only = $this->pdf_html( array( $cards[0] ) );
		self::assertStringNotContainsString( '<div class="attribution">', $saved_only );

		$method = new ReflectionMethod( Territory_Card_Export::class, 'pdf' );
		$bytes  = $method->invoke( null, $cards );
		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 2, $pdf->getPages() );
	}

	/** Dompdf data-URI files are removed even when PDF rendering fails. */
	public function test_pdf_failure_clears_materialized_image_cache(): void {
		$temp_path = tempnam( sys_get_temp_dir(), 'clm-s12-test-' );
		self::assertIsString( $temp_path );
		self::assertNotFalse( file_put_contents( $temp_path, 'private territory image bytes' ) );
		\Dompdf\Image\Cache::addTempImage( 'data:image/jpeg;base64,test-failure', $temp_path, 'territory-card-test' );

		try {
			$method = new ReflectionMethod( Territory_Card_Export::class, 'pdf' );
			$card   = $this->card( 3, 'Failure', array(), array(), 'not-a-timestamp' );
			try {
				$method->invoke( null, array( $card ) );
				self::fail( 'The forced PDF failure did not occur.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'Territory map-card PDF generation failed.', $exception->getMessage() );
			}
			self::assertFileDoesNotExist( $temp_path );
		} finally {
			\Dompdf\Image\Cache::clear();
			if ( file_exists( $temp_path ) ) {
				unlink( $temp_path );
			}
		}
	}

	/** Fatal-path cleanup is exact, best effort, and disabled after normal cleanup. */
	public function test_pdf_shutdown_cleanup_is_narrow_and_deactivatable(): void {
		$create   = new ReflectionMethod( Territory_Card_Export::class, 'private_temp_directory' );
		$register = new ReflectionMethod( Territory_Card_Export::class, 'register_shutdown_cleanup' );
		$remove   = new ReflectionMethod( Territory_Card_Export::class, 'remove_private_temp_directory' );
		$target   = $create->invoke( null );
		$neighbor = $create->invoke( null );
		$inactive = $create->invoke( null );
		self::assertIsString( $target );
		self::assertIsString( $neighbor );
		self::assertIsString( $inactive );
		self::assertNotFalse( file_put_contents( $target . DIRECTORY_SEPARATOR . 'private-map.jpg', 'target bytes' ) );
		self::assertNotFalse( file_put_contents( $neighbor . DIRECTORY_SEPARATOR . 'private-map.jpg', 'neighbor bytes' ) );
		self::assertNotFalse( file_put_contents( $inactive . DIRECTORY_SEPARATOR . 'private-map.jpg', 'inactive bytes' ) );

		try {
			$target_cleanup = $register->invoke( null, $target );
			self::assertIsArray( $target_cleanup );
			self::assertIsCallable( $target_cleanup['run'] ?? null );
			$target_cleanup['run']();
			self::assertDirectoryDoesNotExist( $target );
			self::assertDirectoryExists( $neighbor );

			$inactive_cleanup = $register->invoke( null, $inactive );
			self::assertIsArray( $inactive_cleanup );
			self::assertIsCallable( $inactive_cleanup['deactivate'] ?? null );
			self::assertIsCallable( $inactive_cleanup['run'] ?? null );
			$inactive_cleanup['deactivate']();
			$inactive_cleanup['run']();
			self::assertDirectoryExists( $inactive );
			self::assertFileExists( $inactive . DIRECTORY_SEPARATOR . 'private-map.jpg' );
		} finally {
			foreach ( array( $target, $neighbor, $inactive ) as $path ) {
				if ( is_dir( $path ) ) {
					$remove->invoke( null, $path );
				}
			}
		}
	}

	/** The renderer uses an owned private directory below canonical system temp. */
	public function test_pdf_temp_directory_is_private_and_request_specific(): void {
		$create = new ReflectionMethod( Territory_Card_Export::class, 'private_temp_directory' );
		$remove = new ReflectionMethod( Territory_Card_Export::class, 'remove_private_temp_directory' );
		$path   = $create->invoke( null );
		self::assertIsString( $path );

		try {
			$system_temp = realpath( sys_get_temp_dir() );
			self::assertIsString( $system_temp );
			self::assertStringStartsWith( $system_temp . DIRECTORY_SEPARATOR . 'clm-overseer-suite-pdf' . DIRECTORY_SEPARATOR . 'render-', $path );
			self::assertDirectoryIsWritable( $path );
			self::assertFalse( is_link( $path ) );
			if ( DIRECTORY_SEPARATOR === '/' ) {
				$mode = fileperms( $path );
				self::assertIsInt( $mode );
				self::assertSame( 0, $mode & 0077 );
			}
		} finally {
			$remove->invoke( null, $path );
		}
		self::assertDirectoryDoesNotExist( $path );
	}

	/** Public WordPress paths and symbolic-link temp candidates fail closed. */
	public function test_pdf_temp_directory_rejects_public_and_symlink_candidates(): void {
		$validate   = new ReflectionMethod( Territory_Card_Export::class, 'validated_private_temp_directory' );
		$public     = realpath( ABSPATH );
		$public_dir = is_string( $public ) ? dirname( $public ) : '';
		self::assertIsString( $public );
		try {
			$validate->invoke( null, $public, $public_dir );
			self::fail( 'A public WordPress directory was accepted as PDF temporary storage.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'outside public WordPress paths', $exception->getMessage() );
		}

		$system_temp = realpath( sys_get_temp_dir() );
		self::assertIsString( $system_temp );
		$suffix = bin2hex( random_bytes( 8 ) );
		$target = $system_temp . DIRECTORY_SEPARATOR . 'clm-s12-target-' . $suffix;
		$link   = $system_temp . DIRECTORY_SEPARATOR . 'clm-s12-link-' . $suffix;
		self::assertTrue( mkdir( $target, 0700 ) );
		self::assertTrue( symlink( $target, $link ) );
		try {
			try {
				$validate->invoke( null, $link, $system_temp );
				self::fail( 'A symbolic-link PDF temporary directory was accepted.' );
			} catch ( RuntimeException $exception ) {
				self::assertStringContainsString( 'must not be a symbolic link', $exception->getMessage() );
			}
		} finally {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
			if ( is_dir( $target ) ) {
				rmdir( $target );
			}
		}
	}

	/** Renderer options explicitly disable all executable or networked features. */
	public function test_pdf_renderer_disables_remote_javascript_and_php(): void {
		$source      = file_get_contents( dirname( __DIR__ ) . '/includes/Territory_Card_Export.php' );
		$form_source = file_get_contents( dirname( __DIR__ ) . '/includes/Form_Pdf.php' );
		self::assertIsString( $source );
		self::assertIsString( $form_source );
		self::assertStringContainsString( 'Form_Pdf::assert_available();', $source );
		self::assertStringContainsString( 'Form_Pdf::render(', $source );
		self::assertMatchesRegularExpression( '/Form_Pdf::render\([^;]*\'Territory map-card PDF generation failed\.\',\s*\$temp_dir\s*\);/', $source, 'The private request directory must reach the renderer.' );
		self::assertStringContainsString( 'register_shutdown_function( $run )', $source );
		self::assertStringContainsString( '$shutdown_cleanup[\'deactivate\']()', $source );
		self::assertStringNotContainsString( "function_exists( 'get_temp_dir' )", $source );
		self::assertStringContainsString( 'setIsRemoteEnabled( false )', $form_source );
		self::assertStringContainsString( 'setIsJavascriptEnabled( false )', $form_source );
		self::assertStringContainsString( 'setIsPhpEnabled( false )', $form_source );
		self::assertMatchesRegularExpression( '/setTempDir\(\s*null !== \$temp_dir\s*\? \$temp_dir\s*:/', $form_source );
	}

	/** @return list<array{lat:float,lng:float}> */
	private function boundary(): array {
		return array(
			array( 'lat' => -29.8500, 'lng' => 10.8200 ),
			array( 'lat' => -29.8500, 'lng' => 10.8300 ),
			array( 'lat' => -29.8600, 'lng' => 10.8300 ),
			array( 'lat' => -29.8600, 'lng' => 10.8200 ),
		);
	}

	/** @return list<array{coordinates:list<array{lat:float,lng:float}>}> */
	private function roads(): array {
		return array(
			array(
				'coordinates' => array(
					array( 'lat' => -29.8520, 'lng' => 10.8210 ),
					array( 'lat' => -29.8580, 'lng' => 10.8290 ),
				),
			),
		);
	}

	/**
	 * @param list<array{lat:float,lng:float}>                                  $boundary Boundary.
	 * @param list<array{coordinates:list<array{lat:float,lng:float}>}> $roads    Roads.
	 * @return array<string,mixed>
	 */
	private function card( int $number, string $locality, array $boundary, array $roads, ?string $captured_at = null, ?string $rendered_jpeg = null, string $type = 'house_to_house' ): array {
		return array(
			'territoryId'      => 'territory-' . $number,
			'number'           => $number,
			'locality'         => $locality,
			'territoryType'    => $type,
			'capturedAt'       => $captured_at,
			'renderedJpeg'     => $rendered_jpeg,
			'coordinates'      => $boundary,
			'highlightedRoads' => $roads,
		);
	}

	/** Build a small valid JPEG fixture for the saved-snapshot export branch. */
	private function jpeg( int $width, int $height ): string {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
			self::markTestSkipped( 'GD is required to build an in-memory JPEG fixture.' );
		}
		$image = imagecreatetruecolor( $width, $height );
		self::assertNotFalse( $image );
		$color = imagecolorallocate( $image, 238, 238, 238 );
		self::assertNotFalse( $color );
		imagefill( $image, 0, 0, $color );
		ob_start();
		imagejpeg( $image, null, 80 );
		$bytes = ob_get_clean();
		imagedestroy( $image );
		self::assertIsString( $bytes );
		return $bytes;
	}

	/** @param list<array<string,mixed>> $cards */
	private function pdf_html( array $cards ): string {
		$method = new ReflectionMethod( Territory_Card_Export::class, 'pdf_html' );
		$result = $method->invoke( null, $cards );
		self::assertIsString( $result );
		return $result;
	}
}

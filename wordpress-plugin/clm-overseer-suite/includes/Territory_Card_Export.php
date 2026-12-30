<?php
/**
 * Printable S-12-style territory map cards.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;

defined( 'ABSPATH' ) || exit;

/** Build a bounded, self-contained PDF from an authorized territory selection. */
final class Territory_Card_Export {
	/** Maximum cards accepted by every single-file PDF export path. */
	public const MAX_CARDS              = 50;
	private const MAX_IMAGE_BYTES       = 2_000_000;
	private const MAX_TOTAL_IMAGE_BYTES = 25_165_824;
	private const MAX_BOUNDARY_POINTS   = 5000;
	private const MAX_ROADS             = 500;
	private const MAX_ROAD_POINTS       = 5000;
	private const MAX_RENDER_POINTS     = 25000;
	private const IMAGE_WIDTH           = 1600;
	private const IMAGE_HEIGHT          = 800;
	private const ATTRIBUTION           = 'Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright';
	private const CARE_FOOTER           = 'Please keep this card in the envelope. Do not soil, mark, or bend it. Each time the territory is covered, please inform the brother who cares for the territory files.';

	/**
	 * Build one landscape A4 PDF page per selected territory.
	 *
	 * @param int|null $group_id Authorized group ID, or null for congregation-wide cards.
	 * @param string[] $ids      Canonical territory IDs.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data or bounded output cannot be built.
	 */
	public static function build( ?int $group_id, array $ids ): array {
		$ids      = self::validated_ids( $group_id, $ids );
		$cards    = self::cards( $group_id, $ids );
		$bytes    = self::pdf( $cards );
		$filename = 1 === count( $cards )
			? self::single_filename( $cards[0] )
			: ( null === $group_id ? 'territory-map-cards-congregation.pdf' : sprintf( 'territory-map-cards-group-%d.pdf', $group_id ) );

		return array(
			'mime'     => 'application/pdf',
			'filename' => $filename,
			'bytes'    => $bytes,
			'count'    => count( $cards ),
		);
	}

	/**
	 * Build one responsible-service-group batch across independently stored card scopes.
	 *
	 * @param int      $allocation_group_id Current responsible service-group identifier.
	 * @param string[] $ids                 Canonical territory IDs.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data or bounded output cannot be built.
	 */
	public static function build_for_allocation( int $allocation_group_id, array $ids ): array {
		$ids   = self::validated_ids( $allocation_group_id, $ids );
		$cards = self::allocation_cards( $allocation_group_id, $ids );
		$bytes = self::pdf( $cards );

		return array(
			'mime'     => 'application/pdf',
			'filename' => self::allocation_filename( $allocation_group_id ),
			'bytes'    => $bytes,
			'count'    => count( $cards ),
		);
	}

	/**
	 * Build one congregation-wide batch across every card's static scope.
	 *
	 * @param string[] $ids Canonical active, non-exception territory IDs.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data or bounded output cannot be built.
	 */
	public static function build_for_congregation( array $ids ): array {
		$ids   = self::validated_ids( null, $ids );
		$cards = self::congregation_cards( $ids );
		$bytes = self::pdf( $cards );

		return array(
			'mime'     => 'application/pdf',
			'filename' => 'territory-map-cards-all.pdf',
			'bytes'    => $bytes,
			'count'    => count( $cards ),
		);
	}

	/**
	 * Return a filename tied to responsibility rather than any card's static scope.
	 *
	 * @param int $allocation_group_id Responsible service-group identifier.
	 * @throws \RuntimeException When the responsible group identifier is invalid.
	 */
	private static function allocation_filename( int $allocation_group_id ): string {
		if ( $allocation_group_id < 1 || $allocation_group_id > 65535 ) {
			throw new \RuntimeException( 'The responsible service group is invalid.' );
		}
		return sprintf( 'territory-map-cards-group-%d.pdf', $allocation_group_id );
	}

	/**
	 * Return an ASCII download name that identifies one card and its locality.
	 *
	 * @param array{number:int,locality:string} $card Normalized card label data.
	 */
	private static function single_filename( array $card ): string {
		$number = (int) $card['number'];
		$slug   = preg_replace( '/[^a-z0-9]+/i', '-', (string) $card['locality'] );
		$slug   = is_string( $slug ) ? strtolower( trim( $slug, '-' ) ) : '';
		$slug   = trim( substr( $slug, 0, 80 ), '-' );

		return sprintf(
			'territory-map-card-%d%s.pdf',
			$number,
			'' === $slug ? '' : '-' . $slug
		);
	}

	/**
	 * Revalidate the renderer boundary independently of the request layer.
	 *
	 * @param int|null $group_id Authorized group ID, or null for congregation-wide cards.
	 * @param string[] $ids      Territory IDs.
	 * @return list<string> Canonical territory IDs.
	 * @throws \RuntimeException When the renderer boundary is invalid.
	 */
	private static function validated_ids( ?int $group_id, array $ids ): array {
		if ( ( null !== $group_id && $group_id < 1 ) || array() === $ids || count( $ids ) > self::MAX_CARDS || ! array_is_list( $ids ) ) {
			throw new \RuntimeException( 'The territory-card export selection is invalid.' );
		}
		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ) {
				throw new \RuntimeException( 'The territory-card export selection is invalid.' );
			}
		}
		if ( count( array_unique( $ids, SORT_STRING ) ) !== count( $ids ) ) {
			throw new \RuntimeException( 'The territory-card export selection is invalid.' );
		}
		$canonical = $ids;
		sort( $canonical, SORT_STRING );
		if ( $canonical !== $ids ) {
			throw new \RuntimeException( 'The territory-card export selection is not canonical.' );
		}
		return $ids;
	}

	/**
	 * Load already-authorized, decrypted export sources from the domain layer.
	 *
	 * @param int|null $group_id Authorized group ID, or null for congregation-wide cards.
	 * @param string[] $ids      Canonical territory IDs.
	 * @return list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}>
	 * @throws \RuntimeException When a source is missing, malformed, or oversized.
	 */
	private static function cards( ?int $group_id, array $ids ): array {
		$sources = Territory_Map_Cards::export_sources( $ids, $group_id );
		return self::normalized_cards(
			$sources,
			$ids,
			static fn( array $source ): bool => array_key_exists( 'groupId', $source ) && $source['groupId'] === $group_id
		);
	}

	/**
	 * Load a responsible-group batch whose static encrypted scopes may differ.
	 *
	 * @param int      $allocation_group_id Responsible service-group identifier.
	 * @param string[] $ids                 Canonical territory IDs.
	 * @return list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}>
	 */
	private static function allocation_cards( int $allocation_group_id, array $ids ): array {
		$sources = Territory_Map_Cards::export_sources_for_allocation( $ids, $allocation_group_id );
		return self::normalized_cards(
			$sources,
			$ids,
			static function ( array $source ) use ( $allocation_group_id ): bool {
				if ( ! array_key_exists( 'groupId', $source ) || ! array_key_exists( 'allocationGroupId', $source ) || $source['allocationGroupId'] !== $allocation_group_id ) {
					return false;
				}
				$group_id = $source['groupId'];
				return null === $group_id || ( is_int( $group_id ) && $group_id > 0 );
			}
		);
	}

	/**
	 * Load an all-card batch while retaining each source's static encryption scope.
	 *
	 * @param string[] $ids Territory IDs.
	 * @return list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}>
	 */
	private static function congregation_cards( array $ids ): array {
		$sources = Territory_Map_Cards::export_sources_for_congregation( $ids );
		return self::normalized_cards(
			$sources,
			$ids,
			static function ( array $source ): bool {
				if ( ! array_key_exists( 'groupId', $source ) ) {
					return false;
				}
				$group_id = $source['groupId'];
				return null === $group_id || ( is_int( $group_id ) && $group_id > 0 );
			}
		);
	}

	/**
	 * Normalize already-authorized export sources at the renderer trust boundary.
	 *
	 * @param array<int,array<string,mixed>> $sources Decrypted domain sources.
	 * @param string[]                       $ids     Canonical territory IDs.
	 * @param callable                       $scope_check Expected source-scope predicate.
	 * @phpstan-param callable(array<string,mixed>): bool $scope_check
	 * @return list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}>
	 * @throws \RuntimeException When a source is missing, malformed, or oversized.
	 */
	private static function normalized_cards( array $sources, array $ids, callable $scope_check ): array {
		if ( count( $sources ) !== count( $ids ) ) {
			throw new \RuntimeException( 'The selected territory cards are unavailable.' );
		}

		$cards             = array();
		$total_image_bytes = 0;
		foreach ( $sources as $index => $source ) {
			$id = (string) ( $source['territoryId'] ?? '' );
			if ( ! is_array( $source ) || 0 !== strcmp( $ids[ $index ], $id ) || ! $scope_check( $source ) ) {
				throw new \RuntimeException( 'The selected territory cards are unavailable.' );
			}
			$image = $source['renderedJpeg'] ?? null;
			if ( null !== $image && ! is_string( $image ) ) {
				throw new \RuntimeException( 'A saved territory map is invalid.' );
			}
			if ( is_string( $image ) ) {
				$total_image_bytes = self::add_image_bytes(
					$total_image_bytes,
					strlen( $image ),
					(int) ( $source['number'] ?? 0 ),
					$id
				);
			}
			$geometry = null === $image
				? self::geometry( $source['currentGeometry'] ?? null )
				: array(
					'coordinates'      => array(),
					'highlightedRoads' => array(),
				);

			$cards[] = array(
				'territoryId'      => $id,
				'number'           => (int) ( $source['number'] ?? 0 ),
				'locality'         => (string) ( $source['locality'] ?? '' ),
				'territoryType'    => Territories::stored_territory_type( array( 'territory_type' => $source['territoryType'] ?? null ) ),
				'capturedAt'       => self::captured_at( $source['capturedAt'] ?? null ),
				'renderedJpeg'     => $image,
				'coordinates'      => $geometry['coordinates'],
				'highlightedRoads' => $geometry['highlightedRoads'],
			);
		}

		return self::sort_cards( $cards );
	}

	/**
	 * Enforce both the saved-card and aggregate image budgets with an actionable card label.
	 *
	 * The domain layer performs the same aggregate preflight from encrypted-row byte
	 * metadata before decryption. This second check keeps the renderer boundary safe
	 * if it is called from another path or receives inconsistent source metadata.
	 *
	 * @param int    $current      Current aggregate image bytes.
	 * @param int    $image_bytes  Next image byte count.
	 * @param int    $number       Territory number.
	 * @param string $territory_id Canonical territory identifier.
	 * @return int Updated aggregate image bytes.
	 * @throws \RuntimeException When one image or the selection is too large.
	 */
	private static function add_image_bytes( int $current, int $image_bytes, int $number, string $territory_id ): int {
		$label = 0 < $number ? sprintf( 'territory %d (%s)', $number, $territory_id ) : sprintf( 'territory %s', $territory_id );
		if ( $image_bytes < 1 || $image_bytes > self::MAX_IMAGE_BYTES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Canonical territory identifiers are not rendered directly.
			throw new \RuntimeException( sprintf( 'The saved map for %s exceeds the 2 MB per-card limit. Re-save that card before exporting.', $label ) );
		}
		if ( $current > self::MAX_TOTAL_IMAGE_BYTES - $image_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Canonical territory identifiers are not rendered directly.
			throw new \RuntimeException( sprintf( 'Adding %s would exceed the 24 MiB territory-card export limit. Export it in a smaller selection.', $label ) );
		}
		return $current + $image_bytes;
	}

	/**
	 * Validate the export-only card capture timestamp.
	 *
	 * @param mixed $value Export-source timestamp.
	 * @return ?string Canonical timestamp or null.
	 * @throws \RuntimeException When a supplied timestamp is not canonical RFC 3339 UTC time.
	 */
	private static function captured_at( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			throw new \RuntimeException( 'A saved territory map capture date is invalid.' );
		}
		$date   = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( ! $date instanceof \DateTimeImmutable
			|| ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) )
			|| $date->format( 'Y-m-d\TH:i:s\Z' ) !== $value
		) {
			throw new \RuntimeException( 'A saved territory map capture date is invalid.' );
		}
		return $value;
	}

	/**
	 * Format a canonical UTC capture timestamp as a site-local printed date.
	 *
	 * @param ?string $captured_at Canonical capture timestamp.
	 * @return ?string Printed date or null.
	 * @throws \RuntimeException When the validated timestamp cannot be parsed again.
	 */
	private static function capture_date_label( ?string $captured_at ): ?string {
		if ( null === $captured_at ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $captured_at, new \DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( 'A saved territory map capture date is invalid.' );
		}
		return wp_date( 'j F Y', $date->getTimestamp(), wp_timezone() );
	}

	/**
	 * Put printed cards in human territory-number order, with a stable ID tie-break.
	 *
	 * @param list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}> $cards Cards.
	 * @return list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}>
	 */
	private static function sort_cards( array $cards ): array {
		usort(
			$cards,
			static function ( array $left, array $right ): int {
				$number = $left['number'] <=> $right['number'];
				return 0 !== $number ? $number : strcmp( $left['territoryId'], $right['territoryId'] );
			}
		);
		return $cards;
	}

	/**
	 * Normalize the domain layer's already-decrypted current geometry fallback.
	 *
	 * @param mixed $raw Current geometry object.
	 * @return array{coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}
	 * @throws \RuntimeException When current geometry is malformed or oversized.
	 */
	private static function geometry( mixed $raw ): array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			throw new \RuntimeException( 'Current territory geometry is unavailable.' );
		}
		$geometry = $raw;

		$coordinates = self::points( $geometry['boundary'] ?? array(), self::MAX_BOUNDARY_POINTS, 'territory boundary' );
		$roads_raw   = $geometry['highlights'] ?? array();
		if ( ! is_array( $roads_raw ) || ! array_is_list( $roads_raw ) || count( $roads_raw ) > self::MAX_ROADS ) {
			throw new \RuntimeException( 'Stored territory roads are invalid.' );
		}
		$roads        = array();
		$total_points = count( $coordinates );
		foreach ( $roads_raw as $road ) {
			if ( ! is_array( $road ) ) {
				throw new \RuntimeException( 'Stored territory roads are invalid.' );
			}
			$points = self::points( $road['points'] ?? null, self::MAX_ROAD_POINTS, 'highlighted road' );
			if ( array() !== $points && count( $points ) < 2 ) {
				throw new \RuntimeException( 'Stored territory roads are invalid.' );
			}
			$total_points += count( $points );
			if ( $total_points > self::MAX_RENDER_POINTS ) {
				throw new \RuntimeException( 'Stored territory geometry is too large to render.' );
			}
			if ( array() !== $points ) {
				$roads[] = array( 'coordinates' => $points );
			}
		}

		return array(
			'coordinates'      => $coordinates,
			'highlightedRoads' => $roads,
		);
	}

	/**
	 * Normalize a bounded point list.
	 *
	 * @param mixed  $raw   Point list.
	 * @param int    $limit Maximum points.
	 * @param string $field Internal field label.
	 * @return list<array{lat:float,lng:float}>
	 * @throws \RuntimeException When a coordinate is malformed or oversized.
	 */
	private static function points( mixed $raw, int $limit, string $field ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field label, never rendered.
			throw new \RuntimeException( 'Stored ' . $field . ' geometry is invalid.' );
		}
		$points = array();
		foreach ( $raw as $point ) {
			if ( ! is_array( $point ) || ! isset( $point['lat'], $point['lng'] ) || ( ! is_int( $point['lat'] ) && ! is_float( $point['lat'] ) ) || ( ! is_int( $point['lng'] ) && ! is_float( $point['lng'] ) ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field label, never rendered.
				throw new \RuntimeException( 'Stored ' . $field . ' geometry is invalid.' );
			}
			$lat = (float) $point['lat'];
			$lng = (float) $point['lng'];
			if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field label, never rendered.
				throw new \RuntimeException( 'Stored ' . $field . ' geometry is invalid.' );
			}
			$points[] = array(
				'lat' => $lat,
				'lng' => $lng,
			);
		}
		return $points;
	}

	/**
	 * Render the PDF with network, JavaScript, and embedded PHP disabled.
	 *
	 * @param list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}> $cards Cards.
	 * @return string PDF bytes.
	 * @throws \RuntimeException When Dompdf is unavailable or cannot safely render.
	 */
	private static function pdf( array $cards ): string {
		Form_Pdf::assert_available();

		$temp_dir         = null;
		$shutdown_cleanup = null;
		try {
			$temp_dir         = self::private_temp_directory();
			$shutdown_cleanup = self::register_shutdown_cleanup( $temp_dir );
			return Form_Pdf::render(
				self::pdf_html( $cards ),
				'landscape',
				'DejaVu Sans',
				'Territory map-card PDF generation failed.',
				$temp_dir
			);
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is chained, not rendered.
			throw new \RuntimeException( 'Territory map-card PDF generation failed.', 0, $exception );
		} finally {
			// Release cyclic canvas references, then clear Dompdf's static
			// data-URI cache even when HTML generation or rendering failed.
			$cache_cleared     = false;
			$directory_removed = false;
			try {
				gc_collect_cycles();
				\Dompdf\Image\Cache::clear();
				$cache_cleared = true;
			} finally {
				try {
					if ( is_string( $temp_dir ) ) {
						self::remove_private_temp_directory( $temp_dir );
					}
					$directory_removed = true;
				} finally {
					// Keep the shutdown fallback armed when either normal cleanup step
					// fails; otherwise make its already-registered callback a no-op.
					if ( $cache_cleared && $directory_removed && is_array( $shutdown_cleanup ) ) {
						$shutdown_cleanup['deactivate']();
					}
				}
			}
		}
	}

	/**
	 * Arm a best-effort fatal-error fallback for one exact request directory.
	 *
	 * PHP does not run a finally block after every fatal termination (notably an
	 * exhausted memory limit). The registered callback therefore remains armed
	 * until both normal cleanup steps complete, then becomes a no-op.
	 *
	 * @param string $path Canonical request directory.
	 * @return array{deactivate:\Closure():void,run:\Closure():void} Cleanup controls.
	 */
	private static function register_shutdown_cleanup( string $path ): array {
		$active = true;
		$run    = static function () use ( &$active, $path ): void {
			if ( ! $active ) {
				return;
			}
			$active = false;
			self::best_effort_shutdown_cleanup( $path );
		};
		register_shutdown_function( $run );

		return array(
			'deactivate' => static function () use ( &$active ): void {
				$active = false;
			},
			'run'        => $run,
		);
	}

	/**
	 * Retry cache and exact-directory cleanup without masking a fatal error.
	 *
	 * @param string $path Canonical request directory captured at registration.
	 */
	private static function best_effort_shutdown_cleanup( string $path ): void {
		try {
			gc_collect_cycles();
			\Dompdf\Image\Cache::clear();
		} catch ( \Throwable $exception ) {
			// A shutdown handler must not replace the original fatal error.
			unset( $exception );
		}
		try {
			if ( is_dir( $path ) || is_link( $path ) ) {
				self::remove_private_temp_directory( $path );
			}
		} catch ( \Throwable $exception ) {
			// Fail closed: never widen deletion beyond the captured request path.
			unset( $exception );
		}
	}

	/**
	 * Create a request-specific Dompdf directory below a plugin-owned private root.
	 *
	 * @return string Canonical request directory.
	 * @throws \RuntimeException When a private non-public directory cannot be created.
	 */
	private static function private_temp_directory(): string {
		$system_temp = realpath( sys_get_temp_dir() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Validate the canonical system temp root before creating a private child.
		if ( ! is_string( $system_temp ) || ! is_dir( $system_temp ) || ! is_writable( $system_temp ) ) {
			throw new \RuntimeException( 'A private PDF temporary directory is unavailable.' );
		}

		$plugin_temp = $system_temp . DIRECTORY_SEPARATOR . 'clm-overseer-suite-pdf';
		if ( ! file_exists( $plugin_temp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- A private, non-public renderer directory requires an atomic mode-controlled mkdir.
			if ( ! mkdir( $plugin_temp, 0700 ) ) {
				throw new \RuntimeException( 'A private PDF temporary directory could not be created.' );
			}
		}
		$plugin_temp = self::validated_private_temp_directory( $plugin_temp, $system_temp );

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			try {
				$suffix = bin2hex( random_bytes( 16 ) );
			} catch ( \Throwable $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is chained, not rendered.
				throw new \RuntimeException( 'A private PDF temporary directory could not be named.', 0, $exception );
			}
			$request_temp = $plugin_temp . DIRECTORY_SEPARATOR . 'render-' . $suffix;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The unpredictable request directory must be created atomically with private permissions.
			if ( mkdir( $request_temp, 0700 ) ) {
				return self::validated_private_temp_directory( $request_temp, $plugin_temp );
			}
		}
		throw new \RuntimeException( 'A private PDF temporary directory could not be created.' );
	}

	/**
	 * Verify one renderer directory is canonical, private, owned, and non-public.
	 *
	 * @param string $path            Directory to validate.
	 * @param string $expected_parent Canonical expected parent.
	 * @return string Canonical validated directory.
	 * @throws \RuntimeException When any private-directory invariant fails.
	 */
	private static function validated_private_temp_directory( string $path, string $expected_parent ): string {
		if ( is_link( $path ) ) {
			throw new \RuntimeException( 'The PDF temporary directory must not be a symbolic link.' );
		}
		$canonical        = realpath( $path );
		$canonical_parent = realpath( $expected_parent );
		if ( ! is_string( $canonical )
			|| ! is_string( $canonical_parent )
			|| dirname( $canonical ) !== $canonical_parent
			|| ! is_dir( $canonical )
		) {
			throw new \RuntimeException( 'The PDF temporary directory is invalid.' );
		}
		foreach ( self::public_roots() as $public_root ) {
			if ( self::path_is_within( $canonical, $public_root ) ) {
				throw new \RuntimeException( 'The PDF temporary directory must be outside public WordPress paths.' );
			}
		}
		if ( function_exists( 'posix_geteuid' ) ) {
			$owner = fileowner( $canonical );
			if ( ! is_int( $owner ) || posix_geteuid() !== $owner ) {
				throw new \RuntimeException( 'The PDF temporary directory is not owned by the current process.' );
			}
		}
		if ( DIRECTORY_SEPARATOR === '/' ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Renderer material must be inaccessible to group and world users.
			if ( ! chmod( $canonical, 0700 ) ) {
				throw new \RuntimeException( 'The PDF temporary directory permissions could not be secured.' );
			}
			clearstatcache( true, $canonical );
			$mode = fileperms( $canonical );
			if ( ! is_int( $mode ) || 0 !== ( $mode & 0077 ) ) {
				throw new \RuntimeException( 'The PDF temporary directory permissions are not private.' );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Renderer temp paths require a direct writability guarantee.
		if ( ! is_writable( $canonical ) ) {
			throw new \RuntimeException( 'The PDF temporary directory is not writable.' );
		}
		return $canonical;
	}

	/**
	 * Collect canonical public WordPress roots that exist.
	 *
	 * @return list<string> Canonical public WordPress roots.
	 */
	private static function public_roots(): array {
		$roots = array();
		foreach ( array( defined( 'ABSPATH' ) ? ABSPATH : null, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : null ) as $root ) {
			if ( ! is_string( $root ) || '' === $root ) {
				continue;
			}
			$canonical = realpath( $root );
			if ( is_string( $canonical ) ) {
				$roots[] = $canonical;
			}
		}
		return array_values( array_unique( $roots, SORT_STRING ) );
	}

	/**
	 * Return whether a canonical candidate equals or sits below a canonical root.
	 *
	 * @param string $candidate Canonical candidate path.
	 * @param string $root      Canonical root path.
	 */
	private static function path_is_within( string $candidate, string $root ): bool {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$candidate = strtolower( $candidate );
			$root      = strtolower( $root );
		}
		$root = rtrim( $root, DIRECTORY_SEPARATOR );
		return $candidate === $root || str_starts_with( $candidate, $root . DIRECTORY_SEPARATOR );
	}

	/**
	 * Remove only files created inside one validated request directory.
	 *
	 * @param string $path Canonical request directory.
	 * @throws \RuntimeException When cleanup cannot be verified.
	 */
	private static function remove_private_temp_directory( string $path ): void {
		if ( is_link( $path ) || ! is_dir( $path ) || ! str_starts_with( basename( $path ), 'render-' ) ) {
			throw new \RuntimeException( 'The PDF temporary directory could not be safely removed.' );
		}
		$entries = new \FilesystemIterator( $path, \FilesystemIterator::SKIP_DOTS );
		foreach ( $entries as $entry ) {
			if ( ! $entry instanceof \SplFileInfo || $entry->isDir() || $entry->isLink() ) {
				throw new \RuntimeException( 'The PDF temporary directory contains an unexpected entry.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact files are confined to the validated, request-specific private renderer directory.
			if ( ! unlink( $entry->getPathname() ) ) {
				throw new \RuntimeException( 'A PDF temporary file could not be removed.' );
			}
		}
		unset( $entry, $entries );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the exact empty request directory after verified file cleanup.
		if ( ! rmdir( $path ) ) {
			throw new \RuntimeException( 'The PDF temporary directory could not be removed.' );
		}
	}

	/**
	 * Build self-contained PDF source with exactly one card per page.
	 *
	 * @param list<array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>}> $cards Cards.
	 * @return string Escaped HTML.
	 */
	private static function pdf_html( array $cards ): string {
		$pages = '';
		foreach ( $cards as $index => $card ) {
			$class        = 0 < $index ? 'card page-start' : 'card';
			$capture_date = self::capture_date_label( $card['capturedAt'] );
			if ( is_string( $card['renderedJpeg'] ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A validated JPEG is embedded into a self-contained PDF; this is not executable code.
				$encoded     = base64_encode( $card['renderedJpeg'] );
				$map         = '<img class="map-image" alt="" width="1600" height="800" src="data:image/jpeg;base64,' . $encoded . '">';
				$attribution = '';
			} else {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Trusted inline SVG markup is embedded as a non-network image source.
				$encoded     = base64_encode( self::geometry_svg( $card ) );
				$map         = '<img class="map-image" alt="" width="1600" height="800" src="data:image/svg+xml;base64,' . $encoded . '">';
				$attribution = '<div class="attribution">' . self::html( self::ATTRIBUTION ) . '</div>';
			}
			// The S-12 has no place for a type, so only a card that is not house-to-house says it, in the title.
			$title  = 'Territory Map Card' . ( Territories::DEFAULT_TYPE === $card['territoryType'] ? '' : ' – ' . Territories::type_label( $card['territoryType'] ) );
			$pages .= '<section class="' . $class . '"><div class="title">' . self::html( $title ) . '</div><table class="details"><tr>'
				. '<td class="meta locality"><span class="meta-label">Locality:</span> <strong>' . self::html( $card['locality'] ) . '</strong></td>'
				. '<td class="meta captured">' . ( null === $capture_date ? '' : '<span class="meta-label">Captured:</span> <strong>' . self::html( $capture_date ) . '</strong>' ) . '</td>'
				. '<td class="meta territory-number"><span class="meta-label">Terr. No.:</span> <strong>' . (int) $card['number'] . '</strong></td></tr></table>'
				. '<div class="map-frame">' . $map . '</div>' . $attribution
				. '<div class="care">' . self::html( self::CARE_FOOTER ) . '</div><div class="form-number">S-12</div></section>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{size:A4 landscape;margin:8mm}*{box-sizing:border-box}html,body{margin:0;padding:0;color:#111;font-family:"DejaVu Sans",sans-serif}'
			. '.card{overflow:hidden}.page-start{page-break-before:always}.title{height:8mm;line-height:8mm;text-align:center;font-size:17pt;font-weight:700;letter-spacing:.35pt}.details{border-collapse:collapse;width:276mm;height:10mm;margin:0 auto 2mm;table-layout:fixed}.details td{vertical-align:middle}'
			. '.meta{font-size:12pt;line-height:1.2}.locality,.territory-number{width:36%}.locality{text-align:left}.captured{width:28%;text-align:center}.territory-number{text-align:right}.meta-label{font-weight:400;color:#333}.meta strong{font-size:13pt}'
			. '.map-frame{border:1.2pt solid #1f2937;width:276mm;height:138mm;margin:0 auto;overflow:hidden;background:#f5f6f7;text-align:center}.map-image{display:block;width:276mm;height:138mm}'
			. '.attribution{height:5mm;padding-right:1mm;color:#333;font-size:7.5pt;line-height:5mm;text-align:right}.care{border-top:.7pt solid #555;margin-top:2mm;padding-top:2.2mm;text-align:center;font-size:9pt;line-height:1.35}.form-number{text-align:center;font-size:10pt;font-weight:700;margin-top:2mm}'
			. '</style></head><body>' . $pages . '</body></html>';
	}

	/**
	 * Render current geometry without loading remote map imagery.
	 *
	 * @param array{territoryId:string,number:int,locality:string,territoryType:string,capturedAt:?string,renderedJpeg:?string,coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{coordinates:list<array{lat:float,lng:float}>}>} $card Card.
	 * @return string Inline SVG.
	 */
	private static function geometry_svg( array $card ): string {
		$all = $card['coordinates'];
		foreach ( $card['highlightedRoads'] as $road ) {
			$all = array_merge( $all, $road['coordinates'] );
		}
		if ( array() === $all ) {
			return '<svg class="map-svg" xmlns="http://www.w3.org/2000/svg" width="1600" height="800" viewBox="0 0 1600 800" preserveAspectRatio="xMidYMid meet" role="img" aria-label="No saved map available"><rect width="1600" height="800" fill="#f5f6f7"/><path d="M0 200H1600M0 400H1600M0 600H1600M400 0V800M800 0V800M1200 0V800" stroke="#e4e7eb" stroke-width="2"/><text x="800" y="390" text-anchor="middle" font-family="DejaVu Sans, sans-serif" font-size="34" fill="#555">No saved map available</text><text x="800" y="440" text-anchor="middle" font-family="DejaVu Sans, sans-serif" font-size="22" fill="#666">Open this territory and save its map card before exporting.</text></svg>';
		}

		$project = self::projector( $all );
		$svg     = '<svg class="map-svg" xmlns="http://www.w3.org/2000/svg" width="1600" height="800" viewBox="0 0 1600 800" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Territory geometry"><rect width="1600" height="800" fill="#f7f8fa"/><path d="M0 200H1600M0 400H1600M0 600H1600M400 0V800M800 0V800M1200 0V800" stroke="#e2e5e9" stroke-width="2"/>';
		if ( count( $card['coordinates'] ) >= 3 ) {
			$svg .= '<polygon points="' . self::svg_points( $card['coordinates'], $project ) . '" fill="#dce7f8" fill-opacity=".72" stroke="#163f7a" stroke-width="8" stroke-linejoin="round"/>';
		}
		foreach ( $card['highlightedRoads'] as $road ) {
			$svg .= '<polyline points="' . self::svg_points( $road['coordinates'], $project ) . '" fill="none" stroke="#15803d" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"/>';
		}
		$svg .= '<text x="1570" y="770" text-anchor="end" font-family="DejaVu Sans, sans-serif" font-size="18" fill="#555">Current geometry fallback</text></svg>';
		return $svg;
	}

	/**
	 * Build a bounded aspect-preserving projection into the map viewport.
	 *
	 * @param list<array{lat:float,lng:float}> $points All points.
	 * @return callable(array{lat:float,lng:float}):array{x:float,y:float}
	 */
	private static function projector( array $points ): callable {
		$lats     = array_column( $points, 'lat' );
		$lngs     = array_column( $points, 'lng' );
		$min_lat  = min( $lats );
		$max_lat  = max( $lats );
		$min_lng  = min( $lngs );
		$max_lng  = max( $lngs );
		$lat_span = max( 0.000001, $max_lat - $min_lat );
		$lng_span = max( 0.000001, $max_lng - $min_lng );
		$scale    = min( 1500.0 / $lng_span, 700.0 / $lat_span );
		$draw_w   = $lng_span * $scale;
		$draw_h   = $lat_span * $scale;
		$offset_x = ( self::IMAGE_WIDTH - $draw_w ) / 2.0;
		$offset_y = ( self::IMAGE_HEIGHT - $draw_h ) / 2.0;

		return static fn( array $point ): array => array(
			'x' => $offset_x + ( $point['lng'] - $min_lng ) * $scale,
			'y' => $offset_y + ( $max_lat - $point['lat'] ) * $scale,
		);
	}

	/**
	 * Serialize normalized SVG points without locale-dependent numbers.
	 *
	 * @param array<array{lat:float,lng:float}> $points  Points.
	 * @param callable                          $project Projector.
	 */
	private static function svg_points( array $points, callable $project ): string {
		return implode(
			' ',
			array_map(
				static function ( array $point ) use ( $project ): string {
					$xy = $project( $point );
					return number_format( $xy['x'], 2, '.', '' ) . ',' . number_format( $xy['y'], 2, '.', '' );
				},
				$points
			)
		);
	}

	/**
	 * Escape a plain-text value for HTML or inline SVG text context.
	 *
	 * @param string $value Plain text.
	 * @return string Escaped markup text.
	 */
	private static function html( string $value ): string {
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value );
		return htmlspecialchars( is_string( $value ) ? $value : '', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}
}

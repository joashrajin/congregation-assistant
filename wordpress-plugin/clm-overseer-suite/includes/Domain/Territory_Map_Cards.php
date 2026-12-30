<?php
/**
 * Encrypted rendered territory-map card storage.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Territory_Card_Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Domain methods deliberately surface several bounded validation, crypto, and
// persistence exceptions through the central REST controller. Repeating that
// exhaustive union on every method obscures the more useful contract tags.
// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing,Squiz.Commenting.FunctionComment.MissingParamTag,Squiz.Commenting.FunctionComment.IncorrectTypeHint

/** Stores one bounded, encrypted rendered map card per territory. */
final class Territory_Map_Cards {
	public const REST_BODY_MAX_BYTES = 3_500_000;
	public const RENDERER_REVISION   = 1;

	private const IMAGE_PURPOSE          = 'territory.map_card.image';
	private const PAYLOAD_PURPOSE        = 'territory.map_card.payload';
	private const IMAGE_WIDTH            = 1600;
	private const IMAGE_HEIGHT           = 800;
	private const MAX_IMAGE_BYTES        = 2_000_000;
	private const MAX_METADATA_BYTES     = 512_000;
	private const MAX_BOUNDARY_SECTIONS  = 20;
	private const MAX_BOUNDARY_POINTS    = 1000;
	private const MAX_REFERENCE_CARDS    = 500;
	private const MAX_REFERENCE_POINTS   = 100_000;
	private const MAX_HIGHLIGHTS         = 500;
	private const MAX_HIGHLIGHT_POINTS   = 5000;
	private const MAX_TOTAL_POINTS       = 10_000;
	private const MAX_MOBILE_CARDS       = 500;
	private const MAX_EXPORT_IMAGE_BYTES = 25_165_824;
	private const ATTRIBUTION            = '© OpenStreetMap contributors';

	/**
	 * Reveal one saved map card to an authorized territory manager.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array<string,mixed> Card projection, including null fields when no card exists.
	 */
	public static function get( string $territory_id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$territory    = self::territory_row( $territory_id );
		$group_id     = self::stored_scope( $territory['group_id'] ?? null );
		Security::require_scope( $group_id, 'clm_manage_territories' );

		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE territory_id = %s LIMIT 1', Tables::name( 'territory_map_cards' ), $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory map card could not be read.' );
		}
		if ( is_array( $row ) && self::stored_scope( $row['group_id'] ?? null ) !== $group_id ) {
			throw new \RuntimeException( 'The territory map card has invalid ownership.' );
		}

		$card = is_array( $row )
			? self::shape_row( $row, true )
			: self::empty_shape( $territory_id, $group_id );
		Security::require_audit(
			'territory.map_card.reveal',
			'territory_map_card',
			$territory_id,
			$group_id,
			'success',
			array(
				'available' => is_array( $row ),
				'byteSize'  => is_array( $row ) ? (int) ( $row['byte_size'] ?? 0 ) : 0,
			)
		);
		return $card;
	}

	/**
	 * Reveal saved card boundaries for faint overlays in the authorized editor.
	 *
	 * Only encrypted editor metadata is selected. Rendered card images and the
	 * authoritative territory geometry are deliberately excluded.
	 *
	 * @return list<array{territoryId:string,number:int,locality:string,boundarySections:list<list<array{lat:float,lng:float}>>}> Boundary-reference projections.
	 */
	public static function boundary_references(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$group_ids          = Security::current_user_groups();
		$include_unassigned = Security::can_scope( null, 'clm_manage_territories' );
		if ( ! $group_ids && ! $include_unassigned ) {
			return array();
		}
		foreach ( $group_ids as $group_id ) {
			Security::require_scope( $group_id, 'clm_manage_territories' );
		}
		if ( $include_unassigned ) {
			Security::require_scope( null, 'clm_manage_territories' );
		}

		$cards       = Tables::name( 'territory_map_cards' );
		$territories = Tables::name( 'territories' );
		$groups      = Tables::name( 'groups' );
		$scope_where = array();
		$query_args  = array( $cards, $territories, $groups );
		if ( $group_ids ) {
			$placeholders  = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			$scope_where[] = "(t.group_id IN ({$placeholders}) AND g.id IS NOT NULL)";
			$query_args    = array_merge( $query_args, $group_ids );
		}
		if ( $include_unassigned ) {
			$scope_where[] = 't.group_id IS NULL';
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $scope_where contains only fixed fragments and counted %d tokens, and every group remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.id territory_id,t.group_id,t.number,t.locality,c.card_payload_encrypted
				 FROM %i c
				 INNER JOIN %i t ON t.id = c.territory_id AND t.group_id <=> c.group_id
				 LEFT JOIN %i g ON g.id = t.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE ' . implode( ' OR ', $scope_where ) . '
				 ORDER BY t.number,t.id LIMIT 501',
				...$query_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The territory map-card boundary references could not be read.' );
		}
		if ( count( $rows ) > self::MAX_REFERENCE_CARDS ) {
			throw new Domain_Error( 'Territory map-card boundary references exceed the 500-card safety limit.', 409, 'list_limit_exceeded' );
		}

		$allowed_groups = array_fill_keys( array_map( 'strval', $group_ids ), true );
		$references     = array();
		$total_points   = 0;
		foreach ( $rows as $row ) {
			$territory_id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
			$group_id     = self::stored_scope( $row['group_id'] ?? null );
			if ( ( null === $group_id && ! $include_unassigned ) || ( null !== $group_id && ! isset( $allowed_groups[ (string) $group_id ] ) ) ) {
				throw new \RuntimeException( 'A territory map-card boundary reference has invalid ownership.' );
			}
			$boundary_sections = self::decrypt_boundary_sections( $row, $group_id );
			foreach ( $boundary_sections as $section ) {
				$total_points += count( $section );
				if ( $total_points > self::MAX_REFERENCE_POINTS ) {
					throw new Domain_Error( 'Territory map-card boundary references exceed the 100,000-point safety limit.', 409, 'list_limit_exceeded' );
				}
			}
			$references[] = array(
				'territoryId'      => $territory_id,
				'number'           => Input::integer( $row['number'] ?? null, 1, 9999, 'territory number' ),
				'locality'         => Input::text( $row['locality'] ?? null, 190, 'territory locality' ),
				'boundarySections' => $boundary_sections,
			);
		}

		Security::require_audit(
			'territory.map_card.boundary_references.reveal',
			'territory_map_card_collection',
			hash( 'sha256', implode( '|', $group_ids ) . ( $include_unassigned ? '|unassigned' : '' ) ),
			null,
			'success',
			array(
				'groups'      => $include_unassigned ? array_merge( $group_ids, array( 'unassigned' ) ) : $group_ids,
				'count'       => count( $references ),
				'point_count' => $total_points,
			)
		);
		return $references;
	}

	/**
	 * Return the minimized saved-card source used by allocation progress.
	 *
	 * Rendered JPEG bytes, road styling, attribution text, and editor-only
	 * controls are deliberately excluded. Road identifiers and the source
	 * revision are derived on the server from the validated saved metadata so a
	 * client cannot substitute a different road geometry.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array{revision:string,view:array<string,mixed>,boundarySections:list<list<array{lat:float,lng:float}>>,roads:list<array{id:string,osmWayId:?string,name:string,points:list<array{lat:float,lng:float}>}>}|null Minimized source, or null without a saved card.
	 */
	public static function progress_source( string $territory_id ): ?array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		return self::authorized_progress_source( $territory_id, false );
	}

	/**
	 * Capture an allocation source while its importer-owned transaction is held.
	 *
	 * This is an internal cross-domain hook for allocation synchronization. It
	 * deliberately omits the browser-session requirement so WP-CLI import can use
	 * it, but retains manager capability, current scope, authoritative saved-card
	 * validation, decryption, and reveal auditing. The caller must already own a
	 * transaction on this database connection; this method takes or reuses the
	 * territory write lock before reading the saved source.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array{revision:string,view:array<string,mixed>,boundarySections:list<list<array{lat:float,lng:float}>>,roads:list<array{id:string,osmWayId:?string,name:string,points:list<array{lat:float,lng:float}>}>}|null Minimized source, or null without a saved card.
	 * @throws \LogicException When no active transaction can be verified.
	 */
	public static function progress_source_for_locked_allocation_sync( string $territory_id ): ?array {
		Security::require_cap( 'clm_manage_territories' );
		Db::require_transaction();
		return self::authorized_progress_source( $territory_id, true );
	}

	/**
	 * Read and shape one progress source after entry-point guards are enforced.
	 *
	 * @param string $territory_id  Territory identifier.
	 * @param bool   $for_update    Whether to lock the territory source anchor.
	 * @return array{revision:string,view:array<string,mixed>,boundarySections:list<list<array{lat:float,lng:float}>>,roads:list<array{id:string,osmWayId:?string,name:string,points:list<array{lat:float,lng:float}>}>}|null Minimized source, or null without a saved card.
	 */
	private static function authorized_progress_source( string $territory_id, bool $for_update ): ?array {
		global $wpdb;
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$territory    = self::territory_row( $territory_id, $for_update );
		$group_id     = self::stored_scope( $territory['group_id'] ?? null );
		Security::require_scope( $group_id, 'clm_manage_territories' );

		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT territory_id,group_id,card_payload_encrypted FROM %i WHERE territory_id = %s LIMIT 1',
				Tables::name( 'territory_map_cards' ),
				$territory_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory progress map source could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			Security::require_audit(
				'territory.map_card.progress_source.reveal',
				'territory_map_card',
				$territory_id,
				$group_id,
				'success',
				array(
					'available'  => false,
					'road_count' => 0,
				)
			);
			return null;
		}
		if ( self::stored_scope( $row['group_id'] ?? null ) !== $group_id ) {
			throw new \RuntimeException( 'The territory progress map source has invalid ownership.' );
		}

		$metadata       = self::decrypt_metadata( $row, $group_id );
		$roads          = array();
		$duplicate_keys = array();
		foreach ( $metadata['highlights'] as $highlight ) {
			$identity                    = (string) wp_json_encode(
				array(
					'progress-road-v1',
					$highlight['osmWayId'],
					$highlight['name'],
					$highlight['points'],
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
			);
			$base_key                    = hash_hmac( 'sha256', $identity, Crypto::data_subkey( 'territory_map_card.progress_road' ) );
			$ordinal                     = ( $duplicate_keys[ $base_key ] ?? 0 ) + 1;
			$duplicate_keys[ $base_key ] = $ordinal;
			$roads[]                     = array(
				'id'       => 'road_' . substr( hash_hmac( 'sha256', $base_key . "\0" . $ordinal, Crypto::data_subkey( 'territory_map_card.progress_road_id' ) ), 0, 40 ),
				'osmWayId' => $highlight['osmWayId'],
				'name'     => $highlight['name'],
				'points'   => $highlight['points'],
			);
		}

		$source                   = array(
			'view'             => $metadata['view'],
			'boundarySections' => $metadata['boundarySections'],
			'roads'            => $roads,
		);
		$revision_source          = $source;
		$revision_source['roads'] = $roads;
		usort( $revision_source['roads'], static fn( array $left, array $right ): int => strcmp( (string) $left['id'], (string) $right['id'] ) );
		$canonical = (string) wp_json_encode(
			array( 'progress-source-v1', $revision_source ),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
		);
		$result    = array( 'revision' => hash_hmac( 'sha256', $canonical, Crypto::data_subkey( 'territory_map_card.progress_source' ) ) ) + $source;
		Security::require_audit(
			'territory.map_card.progress_source.reveal',
			'territory_map_card',
			$territory_id,
			$group_id,
			'success',
			array(
				'available'  => true,
				'road_count' => count( $roads ),
			)
		);
		return $result;
	}

	/**
	 * Reveal the rendered image and its accessible geometry to a current assignment holder.
	 *
	 * The assignment, user or group allocation, territory, group, and active
	 * status are rechecked in one authoritative join. A direct allocation must
	 * match the current WordPress account; a group allocation is available only
	 * after the current account's authoritative group scope has been enforced.
	 * Only the saved boundary and highlighted paths are returned as an accessible
	 * alternative; view state and editor controls remain manager-only.
	 *
	 * @param string $assignment_id Assignment identifier.
	 * @param string $territory_id  Expected territory identifier.
	 * @param int    $group_id      Expected assignment group identifier.
	 * @return array{renderedImageDataUrl:string,boundarySections:list<list<array{lat:float,lng:float}>>,boundary?:list<array{lat:float,lng:float}>,highlights:list<array{osmWayId:?string,name:string,points:list<array{lat:float,lng:float}>}>,capturedAt:string}|null Minimized accessible snapshot projection.
	 */
	public static function assigned_card_image( string $assignment_id, string $territory_id, int $group_id ): ?array {
		global $wpdb;
		Security::require_cap( 'clm_access_console' );
		Security::require_browser_session();
		$assignment_id = Input::id( $assignment_id, 'assignmentId' );
		$territory_id  = Input::id( $territory_id, 'territoryId' );
		$group_id      = Input::integer( $group_id, 1, PHP_INT_MAX, 'groupId' );
		Security::require_group( $group_id, 'clm_access_console' );

		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.id territory_id,t.group_id,
					c.rendered_image_encrypted,c.card_payload_encrypted,c.byte_size,c.width,c.height,c.key_id,
					c.updated_at card_captured_at
					 FROM %i a
					 INNER JOIN %i t ON t.id = a.territory_id
				 INNER JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL
					 LEFT JOIN %i c ON c.territory_id = t.id AND c.group_id <=> t.group_id
				 WHERE a.id = %s AND a.territory_id = %s AND a.group_id = %d
					AND ((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')
					AND a.date_completed IS NULL
					AND t.status = 'active' AND t.is_exception = 0
				 LIMIT 1",
				Tables::name( 'territory_assignments' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'territory_map_cards' ),
				$assignment_id,
				$territory_id,
				$group_id,
				get_current_user_id()
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The assigned territory map card could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Assigned territory card not found.', 404, 'not_found' );
		}
		$territory_group_id = self::stored_scope( $row['group_id'] ?? null );
		$has_card           = is_string( $row['rendered_image_encrypted'] ?? null ) && '' !== $row['rendered_image_encrypted'];
		$image              = $has_card ? self::decrypt_image( $row, $territory_group_id ) : null;
		$metadata           = $has_card ? self::decrypt_metadata( $row, $territory_group_id ) : null;
		Security::require_audit(
			'territory.assigned_map_card.reveal',
			'territory_map_card',
			$territory_id,
			$group_id,
			'success',
			array(
				'assignmentId' => $assignment_id,
				'available'    => $has_card,
				'byteSize'     => is_string( $image ) ? strlen( $image ) : 0,
			)
		);
		if ( ! is_string( $image ) ) {
			return null;
		}
		$boundary_sections = is_array( $metadata ) ? $metadata['boundarySections'] : array();

		$projection = array(
			'renderedImageDataUrl' => 'data:image/jpeg;base64,' . base64_encode( $image ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- private response serializes validated JPEG bytes.
			'boundarySections'     => $boundary_sections,
			'highlights'           => is_array( $metadata ) ? $metadata['highlights'] : array(),
			'capturedAt'           => self::captured_at( $row['card_captured_at'] ?? null ),
		);
		if ( count( $boundary_sections ) <= 1 ) {
			$projection['boundary'] = $boundary_sections[0] ?? array();
		}
		return $projection;
	}

	/**
	 * List privacy-minimized static cards for one authorized mobile portfolio.
	 *
	 * Authorization is derived and rechecked by Mobile before this query. The
	 * access mode is still part of the SQL predicate so a Group Overseer can
	 * never receive an unassigned card or one allocated outside their verified
	 * active groups.
	 *
	 * @param string    $access_mode Either congregation-wide or allocated access.
	 * @param list<int> $group_ids   Verified active groups for allocated access.
	 * @return list<array<string,mixed>> Metadata-only territory summaries.
	 */
	public static function mobile_cards( string $access_mode, array $group_ids ): array {
		$rows = self::mobile_card_rows( null, $access_mode, $group_ids, 'list' );
		return array_map( array( self::class, 'mobile_card_summary' ), $rows );
	}

	/**
	 * Return one privacy-minimized static-card detail projection.
	 *
	 * The saved editor payload is opened only to derive a de-duplicated list of
	 * road names. Coordinates, boundary sections, view state, and private
	 * territory data never leave this service.
	 *
	 * @param string    $territory_id Territory identifier.
	 * @param string    $access_mode  Either congregation-wide or allocated access.
	 * @param list<int> $group_ids    Verified active groups for allocated access.
	 * @return array<string,mixed> Metadata-only territory detail.
	 */
	public static function mobile_card( string $territory_id, string $access_mode, array $group_ids ): array {
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$rows         = self::mobile_card_rows( $territory_id, $access_mode, $group_ids, 'detail' );
		if ( 1 !== count( $rows ) ) {
			throw new Domain_Error( 'Territory card not found.', 404, 'not_found' );
		}
		$row      = $rows[0];
		$summary  = self::mobile_card_summary( $row );
		$map_card = null;
		$roads    = array();
		if ( self::mobile_row_has_card( $row ) ) {
			$group_id = self::mobile_card_static_scope( $row );
			$image    = self::decrypt_image( self::mobile_card_storage_row( $row ), $group_id );
			$metadata = self::decrypt_metadata( self::mobile_card_storage_row( $row ), $group_id );
			$map_card = self::mobile_map_card_reference( $row, $image );
			foreach ( $metadata['highlights'] ?? array() as $highlight ) {
				$name = is_array( $highlight ) ? trim( (string) ( $highlight['name'] ?? '' ) ) : '';
				if ( '' !== $name ) {
					$roads[ 'road:' . $name ] = $name;
				}
			}
		}
		return $summary + array(
			'mapCard'          => $map_card,
			'highlightedRoads' => array_values( $roads ),
		);
	}

	/**
	 * Decrypt one authorized saved JPEG for an on-demand signed mobile response.
	 *
	 * @param string    $territory_id Territory identifier.
	 * @param string    $access_mode  Either congregation-wide or allocated access.
	 * @param list<int> $group_ids    Verified active groups for allocated access.
	 * @return array{bytes:string,revision:string,byteSize:int,width:int,height:int,capturedAt:string}
	 */
	public static function mobile_card_preview( string $territory_id, string $access_mode, array $group_ids ): array {
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$rows         = self::mobile_card_rows( $territory_id, $access_mode, $group_ids, 'preview' );
		if ( 1 !== count( $rows ) || ! self::mobile_row_has_card( $rows[0] ) ) {
			throw new Domain_Error( 'Territory card preview not found.', 404, 'not_found' );
		}
		$row       = $rows[0];
		$group_id  = self::mobile_card_static_scope( $row );
		$image     = self::decrypt_image( self::mobile_card_storage_row( $row ), $group_id );
		$reference = self::mobile_map_card_reference( $row, $image );
		return array( 'bytes' => $image ) + $reference;
	}

	/**
	 * Return one privacy-minimized static-card detail for a territory whose
	 * ownership has already been verified (e.g., a publisher's own open card).
	 *
	 * @param string $territory_id Verified territory identifier.
	 * @return array<string,mixed> Metadata-only territory detail (mapCard + highlightedRoads, never coordinates or notes).
	 */
	public static function mobile_card_for_territory( string $territory_id ): array {
		return self::mobile_card( $territory_id, 'all', array() );
	}

	/**
	 * Decrypt one saved S-12 JPEG for a territory whose ownership has already
	 * been verified (e.g., a publisher's own open card).
	 *
	 * @param string $territory_id Verified territory identifier.
	 * @return array{bytes:string,revision:string,byteSize:int,width:int,height:int,capturedAt:string}
	 */
	public static function mobile_card_preview_for_territory( string $territory_id ): array {
		return self::mobile_card_preview( $territory_id, 'all', array() );
	}

	/**
	 * Create or replace one rendered map card.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        Rendered image and editor metadata.
	 * @return array<string,mixed> Saved card projection.
	 */
	public static function put( string $territory_id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$territory_id = Input::id( $territory_id, 'territoryId' );
		Input::assert_exact_keys( $input, array( 'renderedImageDataUrl', 'editorMetadata', 'rendererRevision' ), 'map card' );
		if ( ! array_key_exists( 'renderedImageDataUrl', $input ) || ! array_key_exists( 'editorMetadata', $input ) ) {
			throw new Domain_Error( 'renderedImageDataUrl and editorMetadata are required.' );
		}
		self::require_current_renderer_revision( $input['rendererRevision'] ?? null );

		$territory = self::territory_row( $territory_id );
		$group_id  = self::stored_scope( $territory['group_id'] ?? null );
		Security::require_scope( $group_id, 'clm_manage_territories' );
		self::assert_card_editable( $territory );
		$image      = self::rendered_image( $input['renderedImageDataUrl'] );
		$metadata   = self::editor_metadata( $input['editorMetadata'] );
		$now        = Input::now();
		$user_id    = get_current_user_id();
		$created_at = $now;
		$created_by = $user_id > 0 ? $user_id : null;

		Db::transaction(
			static function () use ( $wpdb, $territory_id, $image, $metadata, $now, $user_id, &$group_id, &$created_at, &$created_by ): void {
				$territory = self::territory_row( $territory_id, true );
				$group_id  = self::stored_scope( $territory['group_id'] ?? null );
				Security::require_scope( $group_id, 'clm_manage_territories' );
				self::assert_card_editable( $territory );

				$table = Tables::name( 'territory_map_cards' );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare( 'SELECT * FROM %i WHERE territory_id = %s FOR UPDATE', $table, $territory_id ),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The territory map card could not be locked.' );
				}
				if ( is_array( $existing ) && self::stored_scope( $existing['group_id'] ?? null ) !== $group_id ) {
					throw new \RuntimeException( 'The territory map card has invalid ownership.' );
				}

				$values = self::storage_values( $territory_id, $group_id, $image, $metadata, $now, $user_id );
				if ( is_array( $existing ) ) {
					$created_at = (string) ( $existing['created_at'] ?? $now );
					$created_by = null === ( $existing['created_by'] ?? null ) ? null : (int) $existing['created_by'];
					Db::assert_write(
						$wpdb->update(
							$table,
							$values,
							array(
								'territory_id' => $territory_id,
								'group_id'     => $group_id,
							)
						),
						'The territory map card could not be updated.'
					);
				} else {
					$values['territory_id'] = $territory_id;
					$values['created_by']   = $created_by;
					$values['created_at']   = $created_at;
					Db::assert_write( $wpdb->insert( $table, $values ), 'The territory map card could not be created.' );
				}

				// The saved card is the authoritative map source, so the territory
				// geometry it replaces is rewritten under the same lock.
				$geometry = self::territory_geometry_from_metadata( $metadata );
				Territories::apply_map_card_geometry( $territory_id, $group_id, $geometry['coordinates'], $geometry['highlightedRoads'] );

				Security::require_audit(
					'territory.map_card.update',
					'territory_map_card',
					$territory_id,
					$group_id,
					'success',
					array(
						'created'           => ! is_array( $existing ),
						'byte_size'         => strlen( $image ),
						'geometry_synced'   => ! empty( $geometry['coordinates'] ),
						'renderer_revision' => self::RENDERER_REVISION,
					)
				);
			}
		);

		return self::shape_plain(
			$territory_id,
			$group_id,
			$image,
			$metadata,
			self::RENDERER_REVISION,
			$created_at,
			$now,
			$created_by,
			$user_id > 0 ? $user_id : null,
			true
		);
	}

	/**
	 * Delete a saved map card without deleting the territory.
	 *
	 * @param string $territory_id Territory identifier.
	 */
	public static function delete( string $territory_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$territory    = self::territory_row( $territory_id );
		$group_id     = self::stored_scope( $territory['group_id'] ?? null );
		Security::require_scope( $group_id, 'clm_manage_territories' );
		Db::transaction(
			static function () use ( $territory_id, &$group_id ): void {
				$territory = self::territory_row( $territory_id, true );
				$group_id  = self::stored_scope( $territory['group_id'] ?? null );
				Security::require_scope( $group_id, 'clm_manage_territories' );
				self::delete_for_territory( $territory_id, $group_id, 'territory.map_card.delete' );
			}
		);
	}

	/**
	 * Re-encrypt a saved card when its already-locked territory changes group.
	 *
	 * @param string   $territory_id Territory identifier.
	 * @param int|null $old_group_id Existing group identifier, or null while unassigned.
	 * @param int|null $new_group_id Target group identifier, or null while unassigned.
	 */
	public static function rewrap_for_group_move( string $territory_id, ?int $old_group_id, ?int $new_group_id ): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Territory map-card rewrapping requires a managed transaction.' );
		}
		$territory_id = Input::id( $territory_id, 'territoryId' );
		if (
			( null !== $old_group_id && ( $old_group_id <= 0 || $old_group_id > 65535 ) )
			|| ( null !== $new_group_id && ( $new_group_id <= 0 || $new_group_id > 65535 ) )
			|| $old_group_id === $new_group_id
		) {
			throw new \InvalidArgumentException( 'Territory map-card group move is invalid.' );
		}

		$table = Tables::name( 'territory_map_cards' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE territory_id = %s FOR UPDATE', $table, $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory map card could not be locked for its group move.' );
		}
		if ( ! is_array( $row ) ) {
			return;
		}
		if ( self::stored_scope( $row['group_id'] ?? null ) !== $old_group_id ) {
			throw new \RuntimeException( 'The territory map card has invalid ownership.' );
		}

		$image    = self::decrypt_image( $row, $old_group_id );
		$metadata = self::decrypt_metadata_for_rewrap( $row, $old_group_id );
		Db::assert_write(
			$wpdb->update(
				$table,
				array(
					'group_id'                 => $new_group_id,
					'rendered_image_encrypted' => Crypto::encrypt( $image, self::IMAGE_PURPOSE, $territory_id, $new_group_id ),
					'card_payload_encrypted'   => Security::encrypt_json( $metadata, self::PAYLOAD_PURPOSE, $territory_id, $new_group_id ),
					'key_id'                   => Crypto::key_id(),
				),
				array(
					'territory_id' => $territory_id,
					'group_id'     => $old_group_id,
				)
			),
			'The territory map card could not move with its territory.'
		);
		Security::require_audit(
			'territory.map_card.rewrap',
			'territory_map_card',
			$territory_id,
			$new_group_id,
			'success',
			array( 'fromGroupId' => $old_group_id )
		);
	}

	/**
	 * Delete a card for an already-locked territory.
	 *
	 * @param string   $territory_id Territory identifier.
	 * @param int|null $group_id     Authoritative territory group, or null while unassigned.
	 * @param string   $audit_action Mandatory reason-specific audit action.
	 * @return bool Whether a card existed.
	 */
	public static function delete_for_territory( string $territory_id, ?int $group_id, string $audit_action ): bool {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Territory map-card deletion requires a managed transaction.' );
		}
		$territory_id = Input::id( $territory_id, 'territoryId' );
		if ( null !== $group_id && ( $group_id <= 0 || $group_id > 65535 ) ) {
			throw new \InvalidArgumentException( 'Territory map-card group is invalid.' );
		}
		if ( ! in_array(
			$audit_action,
			array(
				'territory.map_card.delete',
				'territory.map_card.delete_cascade',
				'territory.map_card.invalidate_geometry',
			),
			true
		) ) {
			throw new \InvalidArgumentException( 'Territory map-card deletion audit action is invalid.' );
		}

		$table = Tables::name( 'territory_map_cards' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT territory_id, group_id FROM %i WHERE territory_id = %s FOR UPDATE', $table, $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory map card could not be locked for deletion.' );
		}
		$deleted = is_array( $row );
		if ( $deleted ) {
			if ( self::stored_scope( $row['group_id'] ?? null ) !== $group_id ) {
				throw new \RuntimeException( 'The territory map card has invalid ownership.' );
			}
			Db::assert_write(
				$wpdb->delete(
					$table,
					array(
						'territory_id' => $territory_id,
						'group_id'     => $group_id,
					)
				),
				'The territory map card could not be deleted.'
			);
		}
		Security::require_audit(
			$audit_action,
			'territory_map_card',
			$territory_id,
			$group_id,
			'success',
			array( 'deleted' => $deleted )
		);
		return $deleted;
	}

	/**
	 * Return decrypted card sources for a separately authorized export.
	 *
	 * The caller supplies canonical territory order. Every requested territory
	 * must still belong to the authorized group, while a missing saved card is a
	 * valid null source that the exporter may report or fall back from.
	 *
	 * @param list<string> $territory_ids Territory identifiers in output order.
	 * @param int|null     $group_id       Authorized static group identifier, or null for congregation scope.
	 * @return list<array{territoryId:string,groupId:int|null,number:int,locality:string,territoryType:string,renderedJpeg:?string,capturedAt:?string,currentGeometry:?array<string,mixed>}>
	 */
	public static function export_sources( array $territory_ids, ?int $group_id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		if ( ! array_is_list( $territory_ids ) || count( $territory_ids ) < 1 || count( $territory_ids ) > Territory_Card_Export::MAX_CARDS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation message is returned through the REST error mapper, not rendered here.
			throw new Domain_Error( sprintf( 'Select between 1 and %d territories.', Territory_Card_Export::MAX_CARDS ), 400, 'invalid_input' );
		}
		if ( null === $group_id ) {
			Security::require_all_active_groups( 'clm_manage_territories' );
		} else {
			$group_id = Input::integer( $group_id, 1, PHP_INT_MAX, 'groupId' );
			Security::require_group( $group_id, 'clm_manage_territories' );
		}

		$ordered = array();
		foreach ( $territory_ids as $raw_id ) {
			$id = Input::id( $raw_id, 'territoryId' );
			if ( isset( $ordered[ $id ] ) ) {
				throw new Domain_Error( 'territoryIds must not contain duplicates.' );
			}
			$ordered[ $id ] = count( $ordered );
		}
		$placeholders = implode( ',', array_fill( 0, count( $ordered ), '%s' ) );
		$territories  = Tables::name( 'territories' );
		$cards        = Tables::name( 'territory_map_cards' );
		$query_args   = array( $territories, $cards );
		if ( null === $group_id ) {
			$scope_where = 't.group_id IS NULL';
		} else {
			$scope_where  = 't.group_id = %d';
			$query_args[] = $group_id;
		}
		$query_args   = array_merge( $query_args, array_keys( $ordered ) );
		$query_args[] = Territory_Card_Export::MAX_CARDS + 1;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; the fixed scope fragment and generated identifier fragment contain counted placeholders and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id territory_id,t.group_id,t.number,t.locality,t.territory_type,
					t.geometry_encrypted,t.coordinates,t.highlighted_roads,
					c.rendered_image_encrypted,c.byte_size,c.width,c.height,c.key_id,c.updated_at card_captured_at
				 FROM %i t
				 LEFT JOIN %i c ON c.territory_id = t.id AND c.group_id <=> t.group_id
				 WHERE {$scope_where} AND t.id IN ({$placeholders})
				 ORDER BY BINARY t.id LIMIT %d",
				...$query_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory map-card export sources could not be read.' );
		}
		if ( count( $ordered ) !== count( $rows ) ) {
			throw new Domain_Error( 'One or more territories are unavailable in this scope.', 404, 'not_found' );
		}

		self::assert_export_size( $rows, $ordered, $group_id );

		$result = array_fill( 0, count( $ordered ), null );
		foreach ( $rows as $row ) {
			$id = (string) ( $row['territory_id'] ?? '' );
			if ( ! isset( $ordered[ $id ] ) || ! self::export_row_matches_scope( $row, $group_id ) ) {
				throw new \RuntimeException( 'Territory map-card export ownership is invalid.' );
			}
			$has_card                  = is_string( $row['rendered_image_encrypted'] ?? null ) && '' !== $row['rendered_image_encrypted'];
			$result[ $ordered[ $id ] ] = array(
				'territoryId'     => $id,
				'groupId'         => $group_id,
				'number'          => (int) $row['number'],
				'locality'        => (string) $row['locality'],
				'territoryType'   => Territories::stored_territory_type( $row ),
				'renderedJpeg'    => $has_card ? self::decrypt_image( $row, $group_id ) : null,
				'capturedAt'      => $has_card ? self::captured_at( $row['card_captured_at'] ?? null ) : null,
				'currentGeometry' => $has_card ? null : self::current_geometry( $row ),
			);
		}
		if ( in_array( null, $result, true ) ) {
			throw new \RuntimeException( 'Territory map-card export order is incomplete.' );
		}
		return $result;
	}

	/**
	 * Return one active, non-exception batch across every card's static scope.
	 *
	 * The congregation-wide selector never supplies encryption context. Each row
	 * is joined and decrypted with its persisted static group ID (or null) after
	 * full-congregation access and active static ownership are rechecked.
	 *
	 * @param list<string> $territory_ids Territory identifiers in output order.
	 * @return list<array{territoryId:string,groupId:int|null,number:int,locality:string,territoryType:string,renderedJpeg:?string,capturedAt:?string,currentGeometry:?array<string,mixed>}>
	 */
	public static function export_sources_for_congregation( array $territory_ids ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Security::require_all_active_groups( 'clm_manage_territories' );
		if ( ! array_is_list( $territory_ids ) || count( $territory_ids ) < 1 || count( $territory_ids ) > Territory_Card_Export::MAX_CARDS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation message is returned through the REST error mapper, not rendered here.
			throw new Domain_Error( sprintf( 'Select between 1 and %d territories for an all-card export.', Territory_Card_Export::MAX_CARDS ), 400, 'invalid_input' );
		}

		$ordered = array();
		foreach ( $territory_ids as $raw_id ) {
			$id = Input::id( $raw_id, 'territoryId' );
			if ( isset( $ordered[ $id ] ) ) {
				throw new Domain_Error( 'territoryIds must not contain duplicates.' );
			}
			$ordered[ $id ] = count( $ordered );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ordered ), '%s' ) );
		$territories  = Tables::name( 'territories' );
		$cards        = Tables::name( 'territory_map_cards' );
		$groups       = Tables::name( 'groups' );
		$query_args   = array_merge( array( $territories, $cards, $groups ), array_keys( $ordered ), array( Territory_Card_Export::MAX_CARDS + 1 ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; the generated identifier fragment contains a counted placeholder and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id territory_id,t.group_id,t.status,t.is_exception,
					g.id active_static_group_id,t.number,t.locality,t.territory_type,
					t.geometry_encrypted,t.coordinates,t.highlighted_roads,
					c.rendered_image_encrypted,c.byte_size,c.width,c.height,c.key_id,c.updated_at card_captured_at
				 FROM %i t
				 LEFT JOIN %i c ON c.territory_id = t.id AND c.group_id <=> t.group_id
				 LEFT JOIN %i g ON g.id = t.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE t.status = 'active' AND t.is_exception = 0
					AND t.id IN ({$placeholders})
				 ORDER BY BINARY t.id LIMIT %d",
				...$query_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation territory map-card sources could not be read.' );
		}
		if ( count( $ordered ) !== count( $rows ) ) {
			throw new Domain_Error( 'One or more territories are no longer available for the all-card export.', 404, 'not_found' );
		}

		foreach ( $rows as $row ) {
			$id = (string) ( $row['territory_id'] ?? '' );
			if ( ! isset( $ordered[ $id ] ) ) {
				throw new \RuntimeException( 'Congregation territory map-card ownership is invalid.' );
			}
			$static_group_id = self::stored_scope( $row['group_id'] ?? null );
			if ( null !== $static_group_id ) {
				if ( self::stored_scope( $row['active_static_group_id'] ?? null ) !== $static_group_id ) {
					throw new Domain_Error( 'A selected territory belongs to an inactive static scope.', 403, 'group_forbidden' );
				}
				Security::require_group( $static_group_id, 'clm_manage_territories' );
			}
			if ( ! self::export_row_matches_congregation( $row ) ) {
				throw new \RuntimeException( 'Congregation territory map-card ownership is invalid.' );
			}
		}

		self::assert_export_size( $rows, $ordered, null, null, true );

		$result = array_fill( 0, count( $ordered ), null );
		foreach ( $rows as $row ) {
			$id                        = (string) $row['territory_id'];
			$static_group_id           = self::stored_scope( $row['group_id'] ?? null );
			$has_card                  = is_string( $row['rendered_image_encrypted'] ?? null ) && '' !== $row['rendered_image_encrypted'];
			$result[ $ordered[ $id ] ] = array(
				'territoryId'     => $id,
				'groupId'         => $static_group_id,
				'number'          => (int) $row['number'],
				'locality'        => (string) $row['locality'],
				'territoryType'   => Territories::stored_territory_type( $row ),
				'renderedJpeg'    => $has_card ? self::decrypt_image( $row, $static_group_id ) : null,
				'capturedAt'      => $has_card ? self::captured_at( $row['card_captured_at'] ?? null ) : null,
				'currentGeometry' => $has_card ? null : self::current_geometry( $row ),
			);
		}
		if ( in_array( null, $result, true ) ) {
			throw new \RuntimeException( 'Congregation territory map-card order is incomplete.' );
		}
		return $result;
	}

	/**
	 * Return a responsible-group batch across each card's unchanged static scope.
	 *
	 * Responsibility selects the batch but never supplies encryption context. Every
	 * source is joined and decrypted with its own persisted static group ID (or null),
	 * after both full-congregation access and active static ownership are rechecked.
	 *
	 * @param list<string> $territory_ids      Territory identifiers in output order.
	 * @param int          $allocation_group_id Current responsible service-group identifier.
	 * @return list<array{territoryId:string,groupId:int|null,allocationGroupId:int,number:int,locality:string,territoryType:string,renderedJpeg:?string,capturedAt:?string,currentGeometry:?array<string,mixed>}>
	 */
	public static function export_sources_for_allocation( array $territory_ids, int $allocation_group_id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Security::require_all_active_groups( 'clm_manage_territories' );
		$allocation_group_id = Input::integer( $allocation_group_id, 1, 65535, 'allocationGroupId' );
		Security::require_group( $allocation_group_id, 'clm_manage_territories' );
		if ( ! array_is_list( $territory_ids ) || count( $territory_ids ) < 1 || count( $territory_ids ) > Territory_Card_Export::MAX_CARDS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation message is returned through the REST error mapper, not rendered here.
			throw new Domain_Error( sprintf( 'Select between 1 and %d territories for a responsible-group export.', Territory_Card_Export::MAX_CARDS ), 400, 'invalid_input' );
		}

		$ordered = array();
		foreach ( $territory_ids as $raw_id ) {
			$id = Input::id( $raw_id, 'territoryId' );
			if ( isset( $ordered[ $id ] ) ) {
				throw new Domain_Error( 'territoryIds must not contain duplicates.' );
			}
			$ordered[ $id ] = count( $ordered );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ordered ), '%s' ) );
		$territories  = Tables::name( 'territories' );
		$cards        = Tables::name( 'territory_map_cards' );
		$groups       = Tables::name( 'groups' );
		$query_args   = array_merge( array( $territories, $cards, $groups, $allocation_group_id ), array_keys( $ordered ), array( Territory_Card_Export::MAX_CARDS + 1 ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; the generated identifier fragment contains a counted placeholder and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id territory_id,t.group_id,t.allocation_type,t.allocation_group_id,t.status,t.is_exception,
					g.id active_static_group_id,t.number,t.locality,t.territory_type,
					t.geometry_encrypted,t.coordinates,t.highlighted_roads,
					c.rendered_image_encrypted,c.byte_size,c.width,c.height,c.key_id,c.updated_at card_captured_at
				 FROM %i t
				 LEFT JOIN %i c ON c.territory_id = t.id AND c.group_id <=> t.group_id
				 LEFT JOIN %i g ON g.id = t.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE t.status = 'active' AND t.is_exception = 0
					AND t.allocation_type = 'service_group' AND t.allocation_group_id = %d
					AND t.id IN ({$placeholders})
				 ORDER BY BINARY t.id LIMIT %d",
				...$query_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Responsible-group territory map-card sources could not be read.' );
		}
		if ( count( $ordered ) !== count( $rows ) ) {
			throw new Domain_Error( 'One or more territories are no longer assigned to this responsible group.', 404, 'not_found' );
		}

		foreach ( $rows as $row ) {
			$id = (string) ( $row['territory_id'] ?? '' );
			if ( ! isset( $ordered[ $id ] ) || ! self::export_row_matches_allocation( $row, $allocation_group_id ) ) {
				throw new \RuntimeException( 'Responsible-group territory map-card ownership is invalid.' );
			}
			$static_group_id = self::stored_scope( $row['group_id'] ?? null );
			if ( null !== $static_group_id ) {
				if ( self::stored_scope( $row['active_static_group_id'] ?? null ) !== $static_group_id ) {
					throw new Domain_Error( 'A selected territory belongs to an inactive static scope.', 403, 'group_forbidden' );
				}
				Security::require_group( $static_group_id, 'clm_manage_territories' );
			}
		}

		self::assert_export_size( $rows, $ordered, null, $allocation_group_id );

		$result = array_fill( 0, count( $ordered ), null );
		foreach ( $rows as $row ) {
			$id                        = (string) $row['territory_id'];
			$static_group_id           = self::stored_scope( $row['group_id'] ?? null );
			$has_card                  = is_string( $row['rendered_image_encrypted'] ?? null ) && '' !== $row['rendered_image_encrypted'];
			$result[ $ordered[ $id ] ] = array(
				'territoryId'       => $id,
				'groupId'           => $static_group_id,
				'allocationGroupId' => $allocation_group_id,
				'number'            => (int) $row['number'],
				'locality'          => (string) $row['locality'],
				'territoryType'     => Territories::stored_territory_type( $row ),
				'renderedJpeg'      => $has_card ? self::decrypt_image( $row, $static_group_id ) : null,
				'capturedAt'        => $has_card ? self::captured_at( $row['card_captured_at'] ?? null ) : null,
				'currentGeometry'   => $has_card ? null : self::current_geometry( $row ),
			);
		}
		if ( in_array( null, $result, true ) ) {
			throw new \RuntimeException( 'Responsible-group territory map-card order is incomplete.' );
		}
		return $result;
	}

	/**
	 * Reject an oversized saved-image selection before decrypting any card.
	 *
	 * @param list<array<string,mixed>> $rows     Selected territory/card rows.
	 * @param array<string,int>         $ordered  Canonical requested ID positions.
	 * @param int|null                  $group_id Authorized group identifier, or null for congregation scope.
	 * @param int|null                  $allocation_group_id Responsible-group selector, or null for another export mode.
	 * @param bool                      $congregation_batch  Whether rows may retain different active static scopes.
	 */
	private static function assert_export_size( array $rows, array $ordered, ?int $group_id, ?int $allocation_group_id = null, bool $congregation_batch = false ): void {
		$rows_by_position = array();
		foreach ( $rows as $row ) {
			$id            = Input::id( $row['territory_id'] ?? null, 'territoryId' );
			$scope_matches = $congregation_batch
				? self::export_row_matches_congregation( $row )
				: ( null === $allocation_group_id
					? self::export_row_matches_scope( $row, $group_id )
					: self::export_row_matches_allocation( $row, $allocation_group_id ) );
			if ( ! isset( $ordered[ $id ] ) || isset( $rows_by_position[ $ordered[ $id ] ] ) || ! $scope_matches ) {
				throw new \RuntimeException( 'Territory map-card export ownership is invalid.' );
			}
			$rows_by_position[ $ordered[ $id ] ] = $row;
		}
		if ( count( $rows_by_position ) !== count( $ordered ) ) {
			throw new \RuntimeException( 'Territory map-card export ownership is incomplete.' );
		}

		ksort( $rows_by_position, SORT_NUMERIC );
		$total = 0;
		foreach ( $rows_by_position as $row ) {
			$id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
			if ( ! is_string( $row['rendered_image_encrypted'] ?? null ) || '' === $row['rendered_image_encrypted'] ) {
				continue;
			}
			$size = filter_var( $row['byte_size'] ?? null, FILTER_VALIDATE_INT );
			if ( false === $size || $size < 1 || $size > self::MAX_IMAGE_BYTES ) {
				throw new \RuntimeException( 'A stored territory map image has invalid size metadata.' );
			}
			if ( $total > self::MAX_EXPORT_IMAGE_BYTES - $size ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The identifier is validated and the fixed message is serialized as JSON, not rendered as HTML.
				throw new Domain_Error(
					sprintf(
						'Territory %d (%s) would make the selected saved maps exceed 24 MiB. Select fewer territories and export again.',
						(int) ( $row['number'] ?? 0 ),
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Input::id validated this opaque identifier and the exception is serialized as JSON.
						$id
					),
					413,
					'too_large'
				);
			}
			$total += $size;
		}
	}

	/**
	 * Revalidate the exact persisted scope selected by the export query.
	 *
	 * @param array<string,mixed> $row      Selected territory/card row.
	 * @param int|null            $group_id Authorized group identifier, or null for congregation scope.
	 */
	private static function export_row_matches_scope( array $row, ?int $group_id ): bool {
		if ( self::stored_scope( $row['group_id'] ?? null ) !== $group_id ) {
			return false;
		}
		return true;
	}

	/**
	 * Revalidate one active congregation-batch row and its static scope.
	 *
	 * @param array<string,mixed> $row Selected territory/card row.
	 */
	private static function export_row_matches_congregation( array $row ): bool {
		$stored_exception = filter_var( $row['is_exception'] ?? null, FILTER_VALIDATE_INT );
		if ( 'active' !== ( $row['status'] ?? null ) || false === $stored_exception || 0 !== (int) $stored_exception ) {
			return false;
		}
		$static_group_id = self::stored_scope( $row['group_id'] ?? null );
		return null === $static_group_id || self::stored_scope( $row['active_static_group_id'] ?? null ) === $static_group_id;
	}

	/**
	 * Revalidate one persisted responsible-group selection row.
	 *
	 * @param array<string,mixed> $row Persisted territory/card row.
	 */
	private static function export_row_matches_allocation( array $row, int $allocation_group_id ): bool {
		$stored_group_id  = filter_var( $row['allocation_group_id'] ?? null, FILTER_VALIDATE_INT );
		$stored_exception = filter_var( $row['is_exception'] ?? null, FILTER_VALIDATE_INT );
		return 'active' === ( $row['status'] ?? null )
			&& false !== $stored_exception
			&& 0 === (int) $stored_exception
			&& 'service_group' === ( $row['allocation_type'] ?? null )
			&& false !== $stored_group_id
			&& $allocation_group_id === (int) $stored_group_id;
	}

	/**
	 * Decrypt and normalize current territory geometry for export fallback.
	 *
	 * @param array<string,mixed> $row Joined territory/card row.
	 * @return array{boundary:list<array{lat:float,lng:float}>,highlights:list<array{name:string,points:list<array{lat:float,lng:float}>}>}
	 */
	private static function current_geometry( array $row ): array {
		$territory_id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
		$group_id     = self::stored_scope( $row['group_id'] ?? null );
		if ( is_string( $row['geometry_encrypted'] ?? null ) && '' !== $row['geometry_encrypted'] ) {
			$geometry = Security::decrypt_json( $row['geometry_encrypted'], 'territory.geometry', $territory_id, $group_id );
		} else {
			$geometry = array(
				'coordinates'      => self::legacy_json_list( $row['coordinates'] ?? null, 'territory coordinates' ),
				'highlightedRoads' => self::legacy_json_list( $row['highlighted_roads'] ?? null, 'highlighted roads' ),
			);
		}

		if ( array_is_list( $geometry ) ) {
			throw new \RuntimeException( 'Stored territory geometry is invalid.' );
		}
		$boundary = self::stored_points( $geometry['coordinates'] ?? array(), 5000, 'territory coordinates' );
		$roads    = $geometry['highlightedRoads'] ?? array();
		if ( ! is_array( $roads ) || ! array_is_list( $roads ) || count( $roads ) > self::MAX_HIGHLIGHTS ) {
			throw new \RuntimeException( 'Stored highlighted-road geometry is invalid.' );
		}
		$highlights   = array();
		$total_points = count( $boundary );
		foreach ( $roads as $index => $raw_road ) {
			if ( ! is_array( $raw_road ) || array_is_list( $raw_road ) ) {
				throw new \RuntimeException( 'Stored highlighted-road geometry is invalid.' );
			}
			$points = self::stored_points( $raw_road['coordinates'] ?? array(), self::MAX_HIGHLIGHT_POINTS, 'highlighted road.' . $index );
			if ( count( $points ) < 2 || ! self::path_has_length( $points ) ) {
				continue;
			}
			$total_points += count( $points );
			if ( $total_points > self::MAX_TOTAL_POINTS ) {
				throw new \RuntimeException( 'Stored territory geometry is too large to export safely.' );
			}
			$highlights[] = array(
				'name'   => Input::text( $raw_road['name'] ?? '', 300, 'highlighted road name' ),
				'points' => $points,
			);
		}

		return array(
			'boundary'   => $boundary,
			'highlights' => $highlights,
		);
	}

	/**
	 * Normalize bounded stored points while tolerating legacy scalar precision and extra keys.
	 *
	 * @return list<array{lat:float,lng:float}>
	 */
	private static function stored_points( mixed $raw, int $maximum, string $field ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > $maximum ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site strings and the exception is never rendered as HTML.
			throw new \RuntimeException( 'Stored ' . $field . ' are invalid.' );
		}
		$points = array();
		foreach ( $raw as $point ) {
			if ( ! is_array( $point )
				|| ! array_key_exists( 'lat', $point )
				|| ! array_key_exists( 'lng', $point )
				|| ! is_numeric( $point['lat'] )
				|| ! is_numeric( $point['lng'] )
			) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site strings and the exception is never rendered as HTML.
				throw new \RuntimeException( 'Stored ' . $field . ' are invalid.' );
			}
			$lat = (float) $point['lat'];
			$lng = (float) $point['lng'];
			if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site strings and the exception is never rendered as HTML.
				throw new \RuntimeException( 'Stored ' . $field . ' are invalid.' );
			}
			$points[] = array(
				'lat' => $lat,
				'lng' => $lng,
			);
		}
		return $points;
	}

	/**
	 * Decode a retained legacy cleartext JSON list without hiding corruption.
	 *
	 * @return list<mixed>
	 */
	private static function legacy_json_list( mixed $raw, string $field ): array {
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			return array();
		}
		try {
			$value = json_decode( (string) $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence error, never rendered as HTML.
			throw new \RuntimeException( 'Stored legacy ' . $field . ' are malformed.', 0, $error );
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence error, never rendered as HTML.
			throw new \RuntimeException( 'Stored legacy ' . $field . ' are malformed.' );
		}
		return $value;
	}

	/**
	 * Map validated card geometry onto the territory geometry contract.
	 *
	 * The territory row stores one boundary ring, so a multi-section card
	 * boundary has no faithful representation there and yields an empty ring
	 * that leaves the stored boundary untouched. Highlighted roads always
	 * follow the card.
	 *
	 * @param array<string,mixed> $metadata Canonical editor metadata.
	 * @return array{coordinates:list<array{lat:float,lng:float}>,highlightedRoads:list<array{name:string,coordinates:list<array{lat:float,lng:float}>}>}
	 */
	private static function territory_geometry_from_metadata( array $metadata ): array {
		$sections   = is_array( $metadata['boundarySections'] ?? null ) ? $metadata['boundarySections'] : array();
		$highlights = is_array( $metadata['highlights'] ?? null ) ? $metadata['highlights'] : array();
		$roads      = array();
		foreach ( $highlights as $highlight ) {
			$roads[] = array(
				'name'        => $highlight['name'],
				'coordinates' => $highlight['points'],
			);
		}
		return array(
			'coordinates'      => 1 === count( $sections ) ? $sections[0] : array(),
			'highlightedRoads' => $roads,
		);
	}

	/**
	 * Encrypt normalized persistence values.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param int|null            $group_id     Group identifier, or null while unassigned.
	 * @param string              $image        Validated JPEG bytes.
	 * @param array<string,mixed> $metadata     Normalized editor metadata.
	 * @param string              $now          UTC database timestamp.
	 * @param int                 $user_id      Current user identifier.
	 * @return array<string,mixed> Database values.
	 */
	private static function storage_values( string $territory_id, ?int $group_id, string $image, array $metadata, string $now, int $user_id ): array {
		return array(
			'group_id'                 => $group_id,
			'rendered_image_encrypted' => Crypto::encrypt( $image, self::IMAGE_PURPOSE, $territory_id, $group_id ),
			'card_payload_encrypted'   => Security::encrypt_json( $metadata, self::PAYLOAD_PURPOSE, $territory_id, $group_id ),
			'renderer_provenance'      => self::renderer_provenance( $territory_id, $image, self::RENDERER_REVISION ),
			'byte_size'                => strlen( $image ),
			'width'                    => self::IMAGE_WIDTH,
			'height'                   => self::IMAGE_HEIGHT,
			'key_id'                   => Crypto::key_id(),
			'updated_by'               => $user_id > 0 ? $user_id : null,
			'updated_at'               => $now,
		);
	}

	/** Reject a map snapshot produced by an older or mismatched browser bundle. */
	private static function require_current_renderer_revision( mixed $value ): void {
		if ( ! is_int( $value ) || self::RENDERER_REVISION !== $value ) {
			throw new Domain_Error(
				'This S-12 editor does not match the current map renderer. Keep this tab open as a reference for any unsaved points. Open Territory Admin in a new tab, or hard-refresh a different tab, then reopen and recreate the card before closing this one.',
				409,
				'stale_map_card_renderer'
			);
		}
	}

	/** Bind a renderer revision to one territory and the exact plaintext JPEG it produced. */
	private static function renderer_provenance( string $territory_id, string $image, int $revision ): string {
		$message = "territory-map-card-renderer\0" . $territory_id . "\0" . $revision . "\0" . $image;
		$digest  = hash_hmac( 'sha256', $message, Crypto::data_subkey( 'territory_map_card.renderer_provenance' ) );
		return $revision . ':' . $digest;
	}

	/** Return a verified stored renderer revision, or null for legacy/tampered provenance. */
	private static function stored_renderer_revision( mixed $value, string $territory_id, string $image ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^([1-9][0-9]{0,4}):([a-f0-9]{64})$/D', $value, $matches ) ) {
			return null;
		}
		$revision = (int) $matches[1];
		if ( $revision <= 0 || $revision > 65535 ) {
			return null;
		}
		$expected = self::renderer_provenance( $territory_id, $image, $revision );
		return hash_equals( $expected, $value ) ? $revision : null;
	}

	/** Validate a canonical JPEG data URL and return raw bytes. */
	private static function rendered_image( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new Domain_Error( 'renderedImageDataUrl must be a JPEG data URL.' );
		}
		$prefix = 'data:image/jpeg;base64,';
		if ( ! str_starts_with( $value, $prefix ) ) {
			throw new Domain_Error( 'renderedImageDataUrl must be a JPEG data URL.' );
		}
		$encoded     = substr( $value, strlen( $prefix ) );
		$max_encoded = 4 * (int) ceil( self::MAX_IMAGE_BYTES / 3 );
		if ( '' === $encoded || strlen( $encoded ) > $max_encoded || 1 !== preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/D', $encoded ) ) {
			throw new Domain_Error( 'The rendered JPEG is invalid or too large.', 413, 'too_large' );
		}
		$image = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes an explicitly validated image data URL, never executable code.
		if ( ! is_string( $image ) || base64_encode( $image ) !== $encoded ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- canonical round-trip validation for image bytes.
			throw new Domain_Error( 'The rendered JPEG encoding is invalid.' );
		}
		self::assert_rendered_image( $image );
		return $image;
	}

	/** Require bounded, exact-dimension JPEG bytes. */
	private static function assert_rendered_image( string $image ): void {
		$bytes = strlen( $image );
		if ( 0 === $bytes || $bytes > self::MAX_IMAGE_BYTES ) {
			throw new Domain_Error( 'The rendered JPEG is invalid or too large.', 413, 'too_large' );
		}
		if ( ! str_starts_with( $image, "\xFF\xD8\xFF" ) || ! str_ends_with( $image, "\xFF\xD9" ) ) {
			throw new Domain_Error( 'The rendered image must be a complete JPEG.' );
		}
		$info = @getimagesizefromstring( $image ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed image warnings are converted to a bounded domain error.
		if ( ! is_array( $info )
			|| self::IMAGE_WIDTH !== (int) $info[0]
			|| self::IMAGE_HEIGHT !== (int) $info[1]
			|| 'image/jpeg' !== strtolower( (string) $info['mime'] )
		) {
			throw new Domain_Error( 'The rendered JPEG must be exactly 1600 by 800 pixels.' );
		}
		$finfo = new \finfo( FILEINFO_MIME_TYPE );
		if ( 'image/jpeg' !== strtolower( (string) $finfo->buffer( $image ) ) ) {
			throw new Domain_Error( 'The rendered image MIME type is invalid.' );
		}
	}

	/**
	 * Normalize the exact editor payload contract.
	 *
	 * @return array<string,mixed>
	 */
	private static function editor_metadata( mixed $value ): array {
		$metadata  = self::normalize_editor_metadata( $value, false );
		$canonical = self::canonical_editor_metadata( $metadata );
		self::assert_metadata_size( $canonical, true );
		return $canonical;
	}

	/**
	 * Revalidate stored metadata while lazily upgrading supported legacy shapes.
	 *
	 * Versions 1 through 3 are size-checked in their original representation before
	 * the canonical version 4 fields are added. This keeps a previously legal
	 * encrypted row readable even when its in-memory projection exceeds the
	 * current write cap by the few bytes needed for the upgrade.
	 *
	 * @return array<string,mixed>
	 */
	private static function stored_editor_metadata( mixed $value ): array {
		return self::canonical_editor_metadata( self::normalize_editor_metadata( $value, true ) );
	}

	/**
	 * Normalize the editor payload while preserving its submitted version shape.
	 *
	 * Version 1 is accepted only for stored encrypted rows. Versions 2 through 4
	 * remain supported rolling-deployment write shapes and are upgraded before
	 * storage. Version 5 is required only to carry a quarter-level zoom, so a
	 * whole-level card keeps the version 4 shape that a rolled-back site reads.
	 *
	 * @return array<string,mixed>
	 */
	private static function normalize_editor_metadata( mixed $value, bool $allow_stored_v1 ): array {
		$metadata            = Input::object( $value );
		$version             = Input::integer( $metadata['version'] ?? null, $allow_stored_v1 ? 1 : 2, 5, 'editorMetadata.version' );
		$uses_boundary_parts = 3 <= $version;
		$has_view_rotation   = 4 <= $version;
		$has_quarter_zoom    = 5 === $version;
		$keys                = $uses_boundary_parts
			? array( 'version', 'view', 'boundarySections', 'highlights', 'roadStyle', 'attribution' )
			: array( 'version', 'view', 'boundary', 'highlights', 'roadStyle', 'attribution' );
		Input::assert_exact_keys( $metadata, $keys, 'editorMetadata' );

		$has_road_style = array_key_exists( 'roadStyle', $metadata );
		if ( 1 < $version && ! $has_road_style ) {
			throw new Domain_Error( 'editorMetadata.roadStyle is required for versions 2 through 5.' );
		}
		if ( 1 === $version && $has_road_style ) {
			throw new Domain_Error( 'editorMetadata.roadStyle requires version 2, 3, 4, or 5.' );
		}
		$road_style = $has_road_style ? self::road_style( $metadata['roadStyle'] ) : null;

		$view = Input::object( $metadata['view'] ?? null );
		Input::assert_exact_keys( $view, $has_view_rotation ? array( 'center', 'zoom', 'rotation' ) : array( 'center', 'zoom' ), 'editorMetadata.view' );
		$center = self::point( $view['center'] ?? null, 'editorMetadata.view.center' );
		if ( $has_quarter_zoom ) {
			$zoom_value = Input::decimal( $view['zoom'] ?? null, 0.0, 19.0, 2, 'editorMetadata.view.zoom' );
			if ( abs( ( $zoom_value * 4 ) - round( $zoom_value * 4 ) ) > 1e-9 ) {
				throw new Domain_Error( 'editorMetadata.view.zoom must use quarter-level increments.' );
			}
			// A whole level keeps its integer encoding so the stored bytes, the size
			// accounting, and the canonical version 4 shape stay identical.
			$zoom = floor( $zoom_value ) === $zoom_value ? (int) $zoom_value : $zoom_value;
		} else {
			$zoom = Input::integer( $view['zoom'] ?? null, 0, 19, 'editorMetadata.view.zoom' );
		}
		if ( $has_view_rotation && ! is_int( $view['rotation'] ?? null ) ) {
			throw new Domain_Error( 'editorMetadata.view.rotation must be an integer.' );
		}
		$rotation = $has_view_rotation
			? Input::integer( $view['rotation'] ?? null, -180, 180, 'editorMetadata.view.rotation' )
			: null;

		if ( $uses_boundary_parts ) {
			$boundary_sections = self::boundary_sections( $metadata['boundarySections'] ?? null );
		} else {
			$legacy_boundary   = Input::array( $metadata['boundary'] ?? null, self::MAX_BOUNDARY_POINTS, 'editorMetadata.boundary' );
			$boundary_sections = $allow_stored_v1 && ! $legacy_boundary
				? array()
				: array( self::boundary_section( $legacy_boundary, 'editorMetadata.boundary' ) );
		}
		$boundary_points = array_sum( array_map( 'count', $boundary_sections ) );

		$highlights       = Input::array( $metadata['highlights'] ?? null, self::MAX_HIGHLIGHTS, 'editorMetadata.highlights' );
		$clean_highlights = array();
		$total_points     = $boundary_points;
		foreach ( $highlights as $index => $raw_highlight ) {
			$highlight = Input::object( $raw_highlight );
			Input::assert_exact_keys( $highlight, array( 'osmWayId', 'name', 'points' ), 'editorMetadata.highlights.' . $index );
			$osm_way_id = $highlight['osmWayId'] ?? null;
			if ( null !== $osm_way_id && ( ! is_string( $osm_way_id ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $osm_way_id ) ) ) {
				throw new Domain_Error( 'editorMetadata highlight osmWayId must be null or a positive decimal string.' );
			}
			$name   = Input::text( $highlight['name'] ?? null, 300, 'editorMetadata highlight name', true );
			$points = Input::array( $highlight['points'] ?? null, self::MAX_HIGHLIGHT_POINTS, 'editorMetadata highlight points' );
			if ( count( $points ) < 2 ) {
				throw new Domain_Error( 'Each editorMetadata highlight requires at least 2 points.' );
			}
			$clean_points = array_map(
				static fn( mixed $point, int $point_index ): array => self::point( $point, 'editorMetadata.highlights.' . $index . '.points.' . $point_index ),
				$points,
				array_keys( $points )
			);
			if ( ! self::path_has_length( $clean_points ) ) {
				throw new Domain_Error( 'Each editorMetadata highlight requires at least 2 distinct points.' );
			}
			$total_points += count( $clean_points );
			if ( $total_points > self::MAX_TOTAL_POINTS ) {
				throw new Domain_Error( 'The editorMetadata payload contains too many map points.', 413, 'too_large' );
			}
			$clean_highlights[] = array(
				'osmWayId' => $osm_way_id,
				'name'     => $name,
				'points'   => $clean_points,
			);
		}

		$attribution = $metadata['attribution'] ?? null;
		if ( self::ATTRIBUTION !== $attribution ) {
			throw new Domain_Error( 'editorMetadata.attribution is invalid.' );
		}
		$clean_view = array(
			'center' => $center,
			'zoom'   => $zoom,
		);
		if ( null !== $rotation ) {
			$clean_view['rotation'] = $rotation;
		}
		$clean = array(
			'version' => $version,
			'view'    => $clean_view,
		);
		if ( $uses_boundary_parts ) {
			$clean['boundarySections'] = $boundary_sections;
		} else {
			$clean['boundary'] = $boundary_sections[0] ?? array();
		}
		$clean['highlights'] = $clean_highlights;
		if ( is_array( $road_style ) ) {
			$clean['roadStyle'] = $road_style;
		}
		$clean['attribution'] = self::ATTRIBUTION;
		self::assert_metadata_size( $clean, $uses_boundary_parts );
		return $clean;
	}

	/**
	 * Convert a validated metadata shape to its lowest canonical version.
	 *
	 * Quarter-level zoom is the only version 5 field, so a whole-level card
	 * canonicalizes to version 4 and stays readable after a plugin rollback.
	 *
	 * @param array<string,mixed> $metadata Version-preserving normalized metadata.
	 * @return array<string,mixed> Canonical metadata.
	 */
	private static function canonical_editor_metadata( array $metadata ): array {
		$version = is_int( $metadata['view']['zoom'] ?? null ) ? 4 : 5;
		if ( 4 <= $metadata['version'] ) {
			$metadata['version'] = $version;
			return $metadata;
		}
		$view             = $metadata['view'];
		$view['rotation'] = 0;
		return array(
			'version'          => $version,
			'view'             => $view,
			'boundarySections' => 3 <= $metadata['version']
				? $metadata['boundarySections']
				: ( $metadata['boundary'] ? array( $metadata['boundary'] ) : array() ),
			'highlights'       => $metadata['highlights'],
			'roadStyle'        => 1 < $metadata['version']
				? $metadata['roadStyle']
				: array(
					'color'   => '#15803d',
					'opacity' => 0.35,
				),
			'attribution'      => $metadata['attribution'],
		);
	}

	/**
	 * Normalize a bounded list of map-card boundary sections.
	 *
	 * @return list<list<array{lat:float,lng:float}>>
	 */
	private static function boundary_sections( mixed $value, bool $validate_simple = true ): array {
		$sections = Input::array( $value, self::MAX_BOUNDARY_SECTIONS, 'editorMetadata.boundarySections' );
		if ( ! $sections ) {
			throw new Domain_Error( 'editorMetadata.boundarySections requires at least one section.' );
		}
		$clean       = array();
		$point_count = 0;
		foreach ( $sections as $index => $section ) {
			$clean_section = self::boundary_section( $section, 'editorMetadata.boundarySections.' . $index, $validate_simple );
			$point_count  += count( $clean_section );
			if ( $point_count > self::MAX_BOUNDARY_POINTS ) {
				throw new Domain_Error( 'editorMetadata.boundarySections contains more than 1,000 points.', 413, 'too_large' );
			}
			$clean[] = $clean_section;
		}
		return $clean;
	}

	/**
	 * Normalize one drawable simple boundary ring.
	 *
	 * @return list<array{lat:float,lng:float}>
	 */
	private static function boundary_section( mixed $value, string $field, bool $validate_simple = true ): array {
		$section = Input::array( $value, self::MAX_BOUNDARY_POINTS, $field );
		if ( count( $section ) < 3 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field paths are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $field . ' requires at least 3 points.' );
		}
		$clean = array_map(
			static fn( mixed $point, int $index ): array => self::point( $point, $field . '.' . $index ),
			$section,
			array_keys( $section )
		);
		if ( $validate_simple ) {
			Polygon_Geometry::assert_simple_polygon( $clean, $field, 'Validated map-card boundary coordinates could not be encoded.' );
		}
		return $clean;
	}

	/**
	 * Require the normalized contract representation to fit the storage cap.
	 *
	 * A canonical version 4 payload may exceed the cap only by the rotation or
	 * boundarySections fields added while upgrading an otherwise legal prior
	 * version. This keeps stale-client writes and canonical responses
	 * round-trippable without relaxing the effective legacy payload cap.
	 *
	 * @param array<string,mixed> $metadata                Normalized editor metadata.
	 * @param bool                $allow_legacy_equivalent Whether an equivalent prior-version shape may establish the size bound.
	 */
	private static function assert_metadata_size( array $metadata, bool $allow_legacy_equivalent = false ): void {
		$json = wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		if ( is_string( $json ) && strlen( $json ) <= self::MAX_METADATA_BYTES ) {
			return;
		}
		if ( $allow_legacy_equivalent && self::legacy_metadata_size_fits( $metadata ) ) {
			return;
		}
		throw new Domain_Error( 'The editorMetadata payload is too large.', 413, 'too_large' );
	}

	/**
	 * Determine whether a canonical payload fits its exact prior-version form.
	 *
	 * @param array<string,mixed> $metadata Canonical editor metadata.
	 */
	private static function legacy_metadata_size_fits( array $metadata ): bool {
		$sections = $metadata['boundarySections'] ?? null;
		$version  = $metadata['version'] ?? null;
		if ( 4 === $version && is_array( $sections ) ) {
			// Only an actual v1-v3 upgrade has a zero-degree rotation. Do not let a
			// new rotated v4 write borrow the legacy size allowance.
			if ( 0 !== ( $metadata['view']['rotation'] ?? null ) ) {
				return false;
			}
			$legacy_v3            = $metadata;
			$legacy_v3['version'] = 3;
			unset( $legacy_v3['view']['rotation'] );
			$json = wp_json_encode( $legacy_v3, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
			if ( is_string( $json ) && strlen( $json ) <= self::MAX_METADATA_BYTES ) {
				return true;
			}
			$metadata = $legacy_v3;
			$version  = 3;
		}
		if ( 3 !== $version || ! is_array( $sections ) || 1 !== count( $sections ) ) {
			return false;
		}
		$legacy = array(
			'version'     => 2,
			'view'        => $metadata['view'],
			'boundary'    => $sections[0],
			'highlights'  => $metadata['highlights'],
			'roadStyle'   => $metadata['roadStyle'],
			'attribution' => $metadata['attribution'],
		);
		$json   = wp_json_encode( $legacy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) && strlen( $json ) <= self::MAX_METADATA_BYTES;
	}

	/**
	 * Normalize the per-card highlighted-road appearance.
	 *
	 * @return array{color:string,opacity:float}
	 */
	private static function road_style( mixed $value ): array {
		$style = Input::object( $value );
		Input::assert_exact_keys( $style, array( 'color', 'opacity' ), 'editorMetadata.roadStyle' );
		$color = strtolower( Input::text( $style['color'] ?? null, 7, 'editorMetadata.roadStyle.color', true ) );
		if ( 1 !== preg_match( '/^#[0-9a-f]{6}$/D', $color ) ) {
			throw new Domain_Error( 'editorMetadata.roadStyle.color must be a six-digit hexadecimal colour.' );
		}
		return array(
			'color'   => $color,
			'opacity' => Input::decimal( $style['opacity'] ?? null, 0.15, 0.7, 2, 'editorMetadata.roadStyle.opacity' ),
		);
	}

	/**
	 * Normalize one finite WGS84 point.
	 *
	 * @return array{lat:float,lng:float}
	 */
	private static function point( mixed $value, string $field ): array {
		$point = Input::object( $value );
		Input::assert_exact_keys( $point, array( 'lat', 'lng' ), $field );
		return array(
			'lat' => Input::decimal( $point['lat'] ?? null, -90.0, 90.0, 8, $field . '.lat' ),
			'lng' => Input::decimal( $point['lng'] ?? null, -180.0, 180.0, 8, $field . '.lng' ),
		);
	}

	/**
	 * Require at least one non-zero segment in a normalized highlight path.
	 *
	 * @param list<array{lat:float,lng:float}> $points Normalized path points.
	 */
	private static function path_has_length( array $points ): bool {
		$first = $points[0];
		foreach ( array_slice( $points, 1 ) as $point ) {
			if ( ! Polygon_Geometry::points_equal( $first, $point ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Load and optionally lock an authoritative territory row.
	 *
	 * @return array<string,mixed>
	 */
	private static function territory_row( string $territory_id, bool $for_update = false ): array {
		global $wpdb;
		$table = Tables::name( 'territories' );
		Db::clear_error();
		$row = $for_update
			? $wpdb->get_row(
				$wpdb->prepare( 'SELECT id, group_id, status, is_exception FROM %i WHERE id = %s FOR UPDATE', $table, $territory_id ),
				ARRAY_A
			)
			: $wpdb->get_row(
				$wpdb->prepare( 'SELECT id, group_id, status, is_exception FROM %i WHERE id = %s', $table, $territory_id ),
				ARRAY_A
			);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		}
		$row['group_id'] = self::stored_scope( $row['group_id'] ?? null );
		return $row;
	}

	/**
	 * Require an editable territory before its S-12 card is created or replaced.
	 *
	 * Retired, transferred, and exception territories are excluded from the card
	 * tools in the browser. The route enforces the same rule so a stale tab or a
	 * crafted request cannot edit their cards either.
	 *
	 * @param array<string,mixed> $territory Authoritative territory row.
	 * @throws Domain_Error When the territory cannot hold an editable card.
	 */
	private static function assert_card_editable( array $territory ): void {
		if ( 'active' !== ( $territory['status'] ?? null ) || ! empty( $territory['is_exception'] ) ) {
			throw new Domain_Error( 'Only an active, non-exception territory can have its S-12 map card edited.', 409, 'territory_not_editable' );
		}
	}

	/**
	 * Normalize a persisted group scope without collapsing null into group zero.
	 *
	 * @return int|null Positive group identifier, or null while unassigned.
	 */
	private static function stored_scope( mixed $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_int( $value ) && ( ! is_string( $value ) || ! ctype_digit( $value ) ) ) {
			throw new \RuntimeException( 'The territory map card has invalid ownership.' );
		}
		$group_id = (int) $value;
		if ( $group_id <= 0 || $group_id > 65535 ) {
			throw new \RuntimeException( 'The territory map card has invalid ownership.' );
		}
		return $group_id;
	}

	/**
	 * Decrypt and revalidate stored image bytes.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 */
	private static function decrypt_image( array $row, ?int $group_id ): string {
		$territory_id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
		$envelope     = $row['rendered_image_encrypted'] ?? null;
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			throw new \RuntimeException( 'The stored territory map image is missing.' );
		}
		$image = Crypto::decrypt( $envelope, self::IMAGE_PURPOSE, $territory_id, $group_id );
		self::assert_rendered_image( $image );
		if ( strlen( $image ) !== (int) ( $row['byte_size'] ?? -1 )
			|| self::IMAGE_WIDTH !== (int) ( $row['width'] ?? 0 )
			|| self::IMAGE_HEIGHT !== (int) ( $row['height'] ?? 0 )
		) {
			throw new \RuntimeException( 'The stored territory map image metadata is invalid.' );
		}
		return $image;
	}

	/**
	 * Decrypt and revalidate stored editor metadata.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 * @return array<string,mixed>
	 */
	private static function decrypt_metadata( array $row, ?int $group_id ): array {
		return self::stored_editor_metadata( self::decrypt_metadata_payload( $row, $group_id ) );
	}

	/**
	 * Decrypt and extract validated boundary sections from stored editor metadata.
	 *
	 * Skips unused view, highlight, road-style, attribution, size, and quadratic
	 * polygon-simplicity revalidation because authenticated ciphertext was
	 * validated on write and boundary references return only boundary rings.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 * @return list<list<array{lat:float,lng:float}>>
	 */
	private static function decrypt_boundary_sections( array $row, ?int $group_id ): array {
		return self::stored_boundary_sections( self::decrypt_metadata_payload( $row, $group_id ) );
	}

	/**
	 * Extract validated boundary sections from a decrypted stored metadata payload.
	 *
	 * Deliberately lenient: it checks the version and the rings themselves (section
	 * and point caps, exact lat/lng keys and ranges) but does not enforce the
	 * exact-key contract of the whole payload, the other fields, the payload size
	 * or ring simplicity. A stored card that the full read refuses can therefore
	 * still give its rings as a reference overlay; a test pins this.
	 *
	 * @return list<list<array{lat:float,lng:float}>>
	 */
	private static function stored_boundary_sections( mixed $value ): array {
		$metadata = Input::object( $value );
		$version  = Input::integer( $metadata['version'] ?? null, 1, 5, 'editorMetadata.version' );
		if ( 3 <= $version ) {
			return self::boundary_sections( $metadata['boundarySections'] ?? null, false );
		}
		$legacy_boundary = Input::array( $metadata['boundary'] ?? null, self::MAX_BOUNDARY_POINTS, 'editorMetadata.boundary' );
		if ( ! $legacy_boundary ) {
			return array();
		}
		return array( self::boundary_section( $legacy_boundary, 'editorMetadata.boundary', false ) );
	}

	/**
	 * Decrypt and validate metadata without changing its persisted version.
	 *
	 * A group move changes only the encryption context. Keeping a bounded legacy
	 * payload in its validated original shape prevents an in-memory upgrade from
	 * creating an oversized v3 row that a subsequent read would reject.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 * @return array<string,mixed>
	 */
	private static function decrypt_metadata_for_rewrap( array $row, ?int $group_id ): array {
		return self::normalize_editor_metadata( self::decrypt_metadata_payload( $row, $group_id ), true );
	}

	/**
	 * Read mobile card rows through one bounded, allocation-aware projection.
	 *
	 * @param string|null $territory_id Optional exact territory identifier.
	 * @param string      $access_mode  Either congregation-wide or allocated access.
	 * @param list<int>   $group_ids    Verified active groups for allocated access.
	 * @param string      $projection    Bounded card columns required by this operation.
	 * @return list<array<string,mixed>> Joined static territory/card rows.
	 */
	private static function mobile_card_rows( ?string $territory_id, string $access_mode, array $group_ids, string $projection ): array {
		global $wpdb;
		if ( ! in_array( $access_mode, array( 'all', 'allocated' ), true ) ) {
			throw new \InvalidArgumentException( 'Invalid mobile territory access mode.' );
		}
		if ( ! in_array( $projection, array( 'list', 'detail', 'preview' ), true ) ) {
			throw new \InvalidArgumentException( 'Invalid mobile territory card projection.' );
		}
		$group_ids = array_values( array_unique( array_map( 'intval', $group_ids ) ) );
		sort( $group_ids, SORT_NUMERIC );
		if ( array_filter( $group_ids, static fn( int $group_id ): bool => $group_id <= 0 ) ) {
			throw new \InvalidArgumentException( 'Invalid mobile territory group scope.' );
		}
		if ( 'allocated' === $access_mode && array() === $group_ids ) {
			return array();
		}

		$where = array( "t.status = 'active'", 't.is_exception = 0' );
		$args  = array(
			Tables::name( 'territories' ),
			Tables::name( 'groups' ),
			Tables::name( 'territory_map_cards' ),
		);
		if ( 'allocated' === $access_mode ) {
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			$where[]      = "t.allocation_type = 'service_group'";
			$where[]      = "t.allocation_group_id IN ({$placeholders})";
			$where[]      = 'allocation_group.id IS NOT NULL';
			$args         = array_merge( $args, $group_ids );
		}
		if ( null !== $territory_id ) {
			$where[] = 't.id = %s';
			$args[]  = $territory_id;
		}
		$card_columns = match ( $projection ) {
			'list' => 'c.group_id card_group_id,CASE WHEN c.territory_id IS NULL THEN 0 ELSE 1 END card_present',
			'preview' => 'c.group_id card_group_id,c.rendered_image_encrypted,c.byte_size,c.width,c.height,c.updated_at card_captured_at',
			'detail' => 'c.group_id card_group_id,c.rendered_image_encrypted,c.card_payload_encrypted,c.byte_size,c.width,c.height,c.updated_at card_captured_at',
		};
		$limit = null === $territory_id ? self::MAX_MOBILE_CARDS + 1 : 2;
		$sql   = "SELECT t.id territory_id,t.group_id static_group_id,t.number,t.locality,t.territory_type,
				t.allocation_type,t.allocation_group_id,t.allocation_purpose,
				t.allocation_assigned_date,t.allocation_estimated_completion_date,
				allocation_group.label allocation_group_label,
				{$card_columns}
			 FROM %i t
			 LEFT JOIN %i allocation_group ON allocation_group.id = t.allocation_group_id
				AND allocation_group.active = 1 AND allocation_group.deleted_at IS NULL
			 LEFT JOIN %i c ON c.territory_id = t.id
			 WHERE " . implode( ' AND ', $where ) . "
			 ORDER BY t.number,t.id LIMIT {$limit}";
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed predicates plus a counted %d list; every dynamic value remains a prepare argument.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Mobile territory cards could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_MOBILE_CARDS ) {
			throw new Domain_Error( 'Territory cards exceed the 500-card safety limit.', 409, 'list_limit_exceeded' );
		}
		return $rows;
	}

	/**
	 * Return whether a joined row has a saved card preview.
	 *
	 * @param array<string,mixed> $row Joined mobile territory row.
	 */
	private static function mobile_row_has_card( array $row ): bool {
		if ( array_key_exists( 'card_present', $row ) ) {
			$has_card = 1 === (int) $row['card_present'];
			if ( $has_card ) {
				self::mobile_card_static_scope( $row );
			}
			return $has_card;
		}
		return is_string( $row['rendered_image_encrypted'] ?? null ) && '' !== $row['rendered_image_encrypted'];
	}

	/**
	 * Return and validate the static encryption scope for one joined card row.
	 *
	 * @param array<string,mixed> $row Joined mobile territory row.
	 */
	private static function mobile_card_static_scope( array $row ): ?int {
		$static_group_id = self::stored_scope( $row['static_group_id'] ?? null );
		if ( self::stored_scope( $row['card_group_id'] ?? null ) !== $static_group_id ) {
			throw new \RuntimeException( 'The territory map card has invalid ownership.' );
		}
		return $static_group_id;
	}

	/**
	 * Adapt joined aliases to the encrypted-card helper contract.
	 *
	 * @param array<string,mixed> $row Joined mobile territory row.
	 * @return array<string,mixed> Stored card row.
	 */
	private static function mobile_card_storage_row( array $row ): array {
		$row['group_id'] = $row['card_group_id'] ?? null;
		return $row;
	}

	/**
	 * Shape one metadata-only mobile card summary.
	 *
	 * @param array<string,mixed> $row Joined mobile territory row.
	 * @return array<string,mixed> Mobile summary projection.
	 */
	private static function mobile_card_summary( array $row ): array {
		$allocation_type = (string) ( $row['allocation_type'] ?? '' );
		if ( ! in_array( $allocation_type, array( 'unassigned', 'service_group', 'midweek_group', 'circuit_overseer' ), true ) ) {
			throw new \RuntimeException( 'A territory has an invalid allocation type.' );
		}
		$allocation_purpose = (string) ( $row['allocation_purpose'] ?? '' );
		if ( ! in_array( $allocation_purpose, array( 'field_service', 'convention_campaign', 'memorial_campaign' ), true ) ) {
			throw new \RuntimeException( 'A territory has an invalid allocation purpose.' );
		}
		$allocation_group_id    = isset( $row['allocation_group_id'] ) ? (int) $row['allocation_group_id'] : 0;
		$allocation_group_label = trim( (string) ( $row['allocation_group_label'] ?? '' ) );
		if ( '' === $allocation_group_label && $allocation_group_id > 0 ) {
			$allocation_group_label = 'Group ' . $allocation_group_id;
		}
		$responsible_label = match ( $allocation_type ) {
			'unassigned' => 'Unassigned',
			'midweek_group' => 'Midweek Group',
			'circuit_overseer' => 'Circuit Overseer',
			'service_group' => $allocation_group_label,
		};
		if ( '' === $responsible_label ) {
			throw new \RuntimeException( 'A territory has an unavailable responsible group.' );
		}
		$assigned_date = self::mobile_optional_date( $row['allocation_assigned_date'] ?? null );
		$estimated     = self::mobile_optional_date( $row['allocation_estimated_completion_date'] ?? null );
		return array(
			'territoryId'             => Input::id( $row['territory_id'] ?? null, 'territoryId' ),
			'number'                  => Input::integer( $row['number'] ?? null, 1, 9999, 'territory number' ),
			'locality'                => Input::text( $row['locality'] ?? '', 190, 'locality' ),
			'territoryType'           => Territories::stored_territory_type( $row ),
			'allocationType'          => $allocation_type,
			'allocationPurpose'       => $allocation_purpose,
			'responsibleLabel'        => $responsible_label,
			'assignedDate'            => $assigned_date,
			'estimatedCompletionDate' => $estimated,
			'hasPreview'              => self::mobile_row_has_card( $row ),
		);
	}

	/** Convert an optional persisted date without accepting malformed storage. */
	private static function mobile_optional_date( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return Input::date( $value, 'territory allocation date' );
	}

	/**
	 * Bind the exact validated JPEG bytes into a signed-response reference.
	 *
	 * @param array<string,mixed> $row   Joined mobile territory row.
	 * @param string              $image Validated JPEG bytes.
	 * @return array{revision:string,byteSize:int,width:int,height:int,capturedAt:string}
	 */
	private static function mobile_map_card_reference( array $row, string $image ): array {
		return array(
			'revision'   => hash( 'sha256', $image ),
			'byteSize'   => strlen( $image ),
			'width'      => self::IMAGE_WIDTH,
			'height'     => self::IMAGE_HEIGHT,
			'capturedAt' => self::mobile_captured_at( $row['card_captured_at'] ?? null ),
		);
	}

	/** Return a validated WordPress UTC timestamp for the mobile contract. */
	private static function mobile_captured_at( mixed $value ): string {
		$canonical = self::captured_at( $value );
		return str_replace( array( 'T', 'Z' ), array( ' ', '' ), $canonical );
	}

	/**
	 * Decrypt the stored editor metadata envelope.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 * @return array<string,mixed>
	 */
	private static function decrypt_metadata_payload( array $row, ?int $group_id ): array {
		$territory_id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
		$envelope     = $row['card_payload_encrypted'] ?? null;
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			throw new \RuntimeException( 'The stored territory map editor payload is missing.' );
		}
		return Security::decrypt_json( $envelope, self::PAYLOAD_PURPOSE, $territory_id, $group_id );
	}

	/** Convert a validated UTC database timestamp to canonical RFC 3339 UTC. */
	private static function captured_at( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) {
			throw new \RuntimeException( 'The stored territory map capture timestamp is invalid.' );
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof \DateTimeImmutable || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw new \RuntimeException( 'The stored territory map capture timestamp is invalid.' );
		}
		return $date->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Shape an encrypted database row.
	 *
	 * @param array<string,mixed> $row Encrypted card database row.
	 * @return array<string,mixed>
	 */
	private static function shape_row( array $row, bool $include_data_url ): array {
		$territory_id = Input::id( $row['territory_id'] ?? null, 'territoryId' );
		$group_id     = self::stored_scope( $row['group_id'] ?? null );
		$image        = self::decrypt_image( $row, $group_id );
		$created_by   = null;
		$updated_by   = null;
		if ( null !== ( $row['created_by'] ?? null ) ) {
			$created_by = (int) $row['created_by'];
		}
		if ( null !== ( $row['updated_by'] ?? null ) ) {
			$updated_by = (int) $row['updated_by'];
		}
		return self::shape_plain(
			$territory_id,
			$group_id,
			$image,
			self::decrypt_metadata( $row, $group_id ),
			self::stored_renderer_revision( $row['renderer_provenance'] ?? null, $territory_id, $image ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			$created_by,
			$updated_by,
			$include_data_url
		);
	}

	/**
	 * Shape validated plaintext without retaining it in a territory row.
	 *
	 * @phpstan-param array<string,mixed> $metadata Validated editor metadata.
	 * @return array<string,mixed>
	 */
	private static function shape_plain(
		string $territory_id,
		?int $group_id,
		string $image,
		array $metadata,
		?int $renderer_revision,
		string $created_at,
		string $updated_at,
		?int $created_by,
		?int $updated_by,
		bool $include_data_url
	): array {
		return array(
			'territoryId'          => $territory_id,
			'groupId'              => $group_id,
			'renderedImageDataUrl' => $include_data_url ? 'data:image/jpeg;base64,' . base64_encode( $image ) : null, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- private response serializes validated JPEG bytes.
			'editorMetadata'       => self::project_editor_metadata( $metadata ),
			'rendererRevision'     => $renderer_revision,
			'byteSize'             => strlen( $image ),
			'width'                => self::IMAGE_WIDTH,
			'height'               => self::IMAGE_HEIGHT,
			'capturedAt'           => self::captured_at( $updated_at ),
			'createdAt'            => $created_at,
			'updatedAt'            => $updated_at,
			'createdBy'            => $created_by,
			'updatedBy'            => $updated_by,
		);
	}

	/**
	 * Add the singular legacy boundary alias only to manager response data.
	 *
	 * @param array<string,mixed> $metadata Canonical editor metadata.
	 * @return array<string,mixed>
	 */
	private static function project_editor_metadata( array $metadata ): array {
		$sections = $metadata['boundarySections'] ?? null;
		if ( is_array( $sections ) && 1 === count( $sections ) ) {
			$metadata['boundary'] = $sections[0];
		}
		return $metadata;
	}

	/**
	 * Return the stable empty-card response.
	 *
	 * @return array<string,mixed>
	 */
	private static function empty_shape( string $territory_id, ?int $group_id ): array {
		return array(
			'territoryId'          => $territory_id,
			'groupId'              => $group_id,
			'renderedImageDataUrl' => null,
			'editorMetadata'       => null,
			'rendererRevision'     => null,
			'byteSize'             => null,
			'width'                => null,
			'height'               => null,
			'capturedAt'           => null,
			'createdAt'            => null,
			'updatedAt'            => null,
			'createdBy'            => null,
			'updatedBy'            => null,
		);
	}
}

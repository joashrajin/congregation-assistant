<?php
/**
 * Authenticated, bounded OpenStreetMap road lookup for territory cards.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Abuse_Control_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Relays one fixed bounded road query without exposing a browser CORS dependency. */
final class Territory_Road_Lookup {
	/** Maximum same-origin REST request size. */
	public const REST_BODY_MAX_BYTES = 2048;

	private const DEFAULT_SERVICE_URL            = 'https://overpass-api.de/api/interpreter';
	private const MAX_RESPONSE_BYTES             = 4_194_304;
	private const MAX_ROADS                      = 500;
	private const MAX_POINTS_PER_ROAD            = 5000;
	private const MAX_TOTAL_POINTS               = 100_000;
	private const EXPANDED_QUERY_TIMEOUT_SECONDS = 10;
	private const EXPANDED_HTTP_TIMEOUT_SECONDS  = 12;
	private const FALLBACK_QUERY_TIMEOUT_SECONDS = 8;
	private const FALLBACK_HTTP_TIMEOUT_SECONDS  = 10;
	private const LEGACY_QUERY_TIMEOUT_SECONDS   = 20;
	private const LEGACY_HTTP_TIMEOUT_SECONDS    = 22;
	private const REQUEST_LOCK_TIMEOUT_SECONDS   = 2;
	// Keep the legacy named-road envelope, but only add the heavier unnamed-road
	// union for practical card-sized searches sent to the shared public provider.
	private const COORDINATE_SCALE                    = 1_000_000;
	private const MAX_LATITUDE_SPAN_UNITS             = 5_000_000;
	private const MAX_LONGITUDE_SPAN_UNITS            = 5_000_000;
	private const MAX_BOUNDING_BOX_AREA_UNITS_SQUARED = 4_000_000_000_000;
	private const UNNAMED_MAX_LATITUDE_SPAN_UNITS     = 100_000;
	private const UNNAMED_MAX_LONGITUDE_SPAN_UNITS    = 100_000;
	private const UNNAMED_MAX_AREA_UNITS_SQUARED      = 2_500_000_000;
	private const MAX_BOUNDING_BOXES                  = 20;
	private const REQUEST_LIMIT                       = 6;
	private const REQUEST_WINDOW_SECONDS              = 60;
	private const UNNAMED_ROAD_HIGHWAY_PATTERN        = '^(motorway|motorway_link|trunk|trunk_link|primary|primary_link'
		. '|secondary|secondary_link|tertiary|tertiary_link|unclassified'
		. '|residential|living_street|road)$';

	/**
	 * Whether a valid server-side road provider is configured.
	 */
	public static function available(): bool {
		return '' !== self::configured_url();
	}

	/**
	 * Resolve the configured provider for server-side use only.
	 *
	 * @return string Validated HTTPS URL or an empty string when disabled.
	 */
	public static function configured_url(): string {
		$url = defined( 'CLM_TERRITORY_OVERPASS_URL' )
			? CLM_TERRITORY_OVERPASS_URL
			: self::DEFAULT_SERVICE_URL;
		$url = is_string( $url ) ? $url : '';
		$url = apply_filters( 'clm_overseer_territory_overpass_url', $url );
		return is_string( $url ) && self::valid_service_url( $url ) ? $url : '';
	}

	/**
	 * Find road ways inside a territory boundary's bounding rectangles.
	 *
	 * Exact polygon vertices never leave the browser. The returned way geometry
	 * is clipped to those vertices by the authenticated editor.
	 *
	 * @param string              $territory_id Territory identifier used to bind authorization.
	 * @param array<string,mixed> $input        Exact REST input object.
	 * @return array{elements:list<array{id:string,tags:array{name:string},geometry:list<array{lat:float,lon:float}>,nodeIds?:list<string>}>,unnamedRoadsIncluded:bool,coverageMode:string} Sanitized ways and search coverage.
	 * @throws Domain_Error When access, input, provider configuration, or the provider response is invalid.
	 */
	public static function lookup( string $territory_id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Territories::require_access( Input::id( $territory_id, 'territoryId' ) );
		Input::assert_exact_keys( $input, array( 'bounds' ), 'road lookup' );
		$bounds                 = self::bounds( $input['bounds'] ?? null );
		$unnamed_roads_included = self::unnamed_roads_included( $bounds );
		$coverage_mode          = $unnamed_roads_included ? 'named_and_unnamed' : 'named_only_large_boundary';
		$url                    = self::configured_url();
		if ( '' === $url ) {
			throw new Domain_Error( 'The approved road lookup service is not configured.', 503, 'road_lookup_unavailable' );
		}
		self::reserve_request_budget( $url );
		$attempt = null;
		try {
			$attempt = self::provider_attempt( $url, $bounds, $unnamed_roads_included, false );
		} catch ( Domain_Error $error ) {
			if ( ! $unnamed_roads_included || 'too_large' !== $error->error_code() ) {
				throw $error;
			}
		}

		$fallback = $unnamed_roads_included && ( null === $attempt || ( ! $attempt['ok'] && $attempt['retryable'] ) );
		if ( $fallback ) {
			self::reserve_request_budget( $url );
			$attempt                = self::provider_attempt( $url, $bounds, false, true );
			$coverage_mode          = 'named_only_provider_fallback';
			$unnamed_roads_included = false;
		}
		if ( ! is_array( $attempt ) || ! $attempt['ok'] ) {
			throw new Domain_Error( 'The road lookup service is temporarily unavailable. Try again shortly.', 503, 'road_lookup_unavailable' );
		}

		return array(
			'elements'             => $attempt['elements'],
			'unnamedRoadsIncluded' => $unnamed_roads_included,
			'coverageMode'         => $coverage_mode,
		);
	}

	/**
	 * Run one bounded provider attempt without exposing provider details.
	 *
	 * @param string                                                     $url             Validated provider URL.
	 * @param list<array{south:float,west:float,north:float,east:float}> $bounds          Validated rectangles.
	 * @param bool                                                       $include_unnamed Whether to request unnamed roads.
	 * @param bool                                                       $fallback        Whether this is the short named-only fallback.
	 * @return array{ok:true,elements:list<array{id:string,tags:array{name:string},geometry:list<array{lat:float,lon:float}>,nodeIds?:list<string>}>}|array{ok:false,retryable:bool} Provider attempt result.
	 * @throws Domain_Error When a valid provider result exceeds a fixed local limit.
	 */
	private static function provider_attempt( string $url, array $bounds, bool $include_unnamed, bool $fallback ): array {
		$query_timeout = $include_unnamed
			? self::EXPANDED_QUERY_TIMEOUT_SECONDS
			: ( $fallback ? self::FALLBACK_QUERY_TIMEOUT_SECONDS : self::LEGACY_QUERY_TIMEOUT_SECONDS );
		$http_timeout  = $include_unnamed
			? self::EXPANDED_HTTP_TIMEOUT_SECONDS
			: ( $fallback ? self::FALLBACK_HTTP_TIMEOUT_SECONDS : self::LEGACY_HTTP_TIMEOUT_SECONDS );
		try {
			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'             => $http_timeout,
					'redirection'         => 0,
					'reject_unsafe_urls'  => true,
					'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
					'headers'             => array(
						'Accept'       => 'application/json',
						'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
					),
					'body'                => array( 'data' => self::query( $bounds, $include_unnamed, $query_timeout ) ),
				)
			);
		} catch ( \Throwable $error ) {
			self::report_provider_failure( get_class( $error ) );
			return array(
				'ok'        => false,
				'retryable' => true,
			);
		}
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'        => false,
				'retryable' => true,
			);
		}

		try {
			$status = wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 300 ) {
				return array(
					'ok'        => false,
					'retryable' => 0 === $status || 408 === $status || $status >= 500,
				);
			}
			$type_value = wp_remote_retrieve_header( $response, 'content-type' );
			$type       = is_scalar( $type_value ) ? strtolower( (string) $type_value ) : '';
			$body       = wp_remote_retrieve_body( $response );
			$length     = wp_remote_retrieve_header( $response, 'content-length' );
			if ( is_scalar( $length ) && 1 === preg_match( '/^\d+$/', trim( (string) $length ) ) && (int) $length > self::MAX_RESPONSE_BYTES ) {
				throw new Domain_Error( 'The road lookup returned too much data. Draw a smaller boundary and try again.', 413, 'too_large' );
			}
			if ( strlen( $body ) > self::MAX_RESPONSE_BYTES ) {
				throw new Domain_Error( 'The road lookup returned too much data. Draw a smaller boundary and try again.', 413, 'too_large' );
			}
			if ( ! str_contains( $type, 'application/json' ) ) {
				return array(
					'ok'        => false,
					'retryable' => true,
				);
			}

			try {
				$data = json_decode( $body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
			} catch ( \JsonException ) {
				return array(
					'ok'        => false,
					'retryable' => true,
				);
			}
			if ( ! is_array( $data ) || array_is_list( $data ) || ! isset( $data['elements'] ) || ! is_array( $data['elements'] ) || ! array_is_list( $data['elements'] ) ) {
				return array(
					'ok'        => false,
					'retryable' => true,
				);
			}
			if ( array_key_exists( 'remark', $data ) && ( ! is_string( $data['remark'] ) || '' !== trim( $data['remark'] ) ) ) {
				return array(
					'ok'        => false,
					'retryable' => true,
				);
			}
			if ( count( $data['elements'] ) > self::MAX_ROADS ) {
				throw new Domain_Error( 'More than 500 roads matched. Draw a smaller boundary and try again.', 413, 'too_large' );
			}

			return array(
				'ok'       => true,
				'elements' => self::sanitize_elements( $data['elements'] ),
			);
		} catch ( Domain_Error $error ) {
			throw $error;
		} catch ( \Throwable $error ) {
			self::report_provider_failure( get_class( $error ) );
			return array(
				'ok'        => false,
				'retryable' => true,
			);
		}
	}

	/**
	 * Record only a fixed diagnostic category for a thrown HTTP hook.
	 *
	 * @param string $category Fixed throwable class name.
	 */
	private static function report_provider_failure( string $category ): void {
		try {
			do_action( 'clm_overseer_internal_error', 'territory_road_lookup_provider', $category );
		} catch ( \Throwable $observer_error ) {
			unset( $observer_error );
		}
	}

	/**
	 * Validate browser-computed rectangles and their aggregate search area.
	 *
	 * A single object remains accepted for rolling compatibility.
	 *
	 * @param mixed $raw Untrusted bounds object or list.
	 * @return list<array{south:float,west:float,north:float,east:float}> Validated bounds.
	 * @throws Domain_Error When a coordinate, ordering, span, or area is invalid.
	 */
	private static function bounds( mixed $raw ): array {
		$is_legacy_object = is_array( $raw ) && ! array_is_list( $raw );
		$items            = $is_legacy_object
			? array( $raw )
			: Input::array( $raw, self::MAX_BOUNDING_BOXES, 'bounds' );
		if ( ! $items ) {
			throw new Domain_Error( 'bounds requires at least one bounding box.' );
		}

		$clean      = array();
		$total_area = 0;
		foreach ( $items as $index => $item ) {
			$field       = $is_legacy_object ? 'bounds' : 'bounds.' . $index;
			$bounds      = self::bound( $item, $field );
			$total_area += self::scaled_span( $bounds['south'], $bounds['north'] ) * self::scaled_span( $bounds['west'], $bounds['east'] );
			if ( $total_area > self::MAX_BOUNDING_BOX_AREA_UNITS_SQUARED ) {
				throw new Domain_Error( 'The road lookup boundaries cover too large an area. Draw smaller boundaries and try again.', 413, 'too_large' );
			}
			$clean[] = $bounds;
		}
		return $clean;
	}

	/**
	 * Validate one browser-computed bounding rectangle.
	 *
	 * @param mixed  $raw   Untrusted bounds object.
	 * @param string $field Field label.
	 * @return array{south:float,west:float,north:float,east:float} Validated bounds.
	 * @throws Domain_Error When a coordinate, ordering, span, or area is invalid.
	 */
	private static function bound( mixed $raw, string $field ): array {
		$bounds = Input::object( $raw );
		Input::assert_exact_keys( $bounds, array( 'south', 'west', 'north', 'east' ), $field );
		$south    = Input::decimal( $bounds['south'] ?? null, -90.0, 90.0, 6, $field . '.south' );
		$west     = Input::decimal( $bounds['west'] ?? null, -180.0, 180.0, 6, $field . '.west' );
		$north    = Input::decimal( $bounds['north'] ?? null, -90.0, 90.0, 6, $field . '.north' );
		$east     = Input::decimal( $bounds['east'] ?? null, -180.0, 180.0, 6, $field . '.east' );
		$lat_span = self::scaled_span( $south, $north );
		$lng_span = self::scaled_span( $west, $east );
		if ( $lat_span <= 0.0 || $lng_span <= 0.0 ) {
			throw new Domain_Error( 'The road lookup bounds must have south below north and west left of east.' );
		}
		if ( $lat_span > self::MAX_LATITUDE_SPAN_UNITS || $lng_span > self::MAX_LONGITUDE_SPAN_UNITS || $lat_span * $lng_span > self::MAX_BOUNDING_BOX_AREA_UNITS_SQUARED ) {
			throw new Domain_Error( 'The road lookup boundary is too large. Draw a smaller boundary and try again.', 413, 'too_large' );
		}
		return compact( 'south', 'west', 'north', 'east' );
	}

	/**
	 * Convert one six-decimal coordinate delta to exact scaled integer units.
	 *
	 * @param float $lower Lower validated coordinate.
	 * @param float $upper Upper validated coordinate.
	 */
	private static function scaled_span( float $lower, float $upper ): int {
		return (int) round( ( $upper - $lower ) * self::COORDINATE_SCALE );
	}

	/**
	 * Whether every rectangle fits the bounded unnamed-road expansion budget.
	 *
	 * Larger legacy requests remain valid and continue to return named roads.
	 *
	 * @param list<array{south:float,west:float,north:float,east:float}> $bounds Validated bounds.
	 */
	private static function unnamed_roads_included( array $bounds ): bool {
		$total_area = 0;
		foreach ( $bounds as $box ) {
			$lat_span = self::scaled_span( $box['south'], $box['north'] );
			$lng_span = self::scaled_span( $box['west'], $box['east'] );
			if ( $lat_span > self::UNNAMED_MAX_LATITUDE_SPAN_UNITS || $lng_span > self::UNNAMED_MAX_LONGITUDE_SPAN_UNITS ) {
				return false;
			}
			$total_area += $lat_span * $lng_span;
			if ( $total_area > self::UNNAMED_MAX_AREA_UNITS_SQUARED ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Build the only upstream query accepted by this relay.
	 *
	 * @param list<array{south:float,west:float,north:float,east:float}> $bounds          Validated bounds.
	 * @param bool                                                       $include_unnamed Whether to add bounded unnamed-road selectors.
	 * @param int                                                        $timeout_seconds Fixed Overpass execution timeout.
	 */
	private static function query( array $bounds, bool $include_unnamed, int $timeout_seconds ): string {
		$statements = array_map(
			static function ( array $box ) use ( $include_unnamed ): string {
				$formatted = self::format_box( $box );
				$named     = 'way["highway"]["name"](' . $formatted . ');';
				if ( ! $include_unnamed ) {
					return $named;
				}
				return $named
					. 'way["highway"~"' . self::UNNAMED_ROAD_HIGHWAY_PATTERN . '"][!"name"](' . $formatted . ');'
					. 'way["highway"="service"][!"name"][!"service"](' . $formatted . ');'
					. 'way["highway"="service"]["service"="alley"][!"name"](' . $formatted . ');';
			},
			$bounds
		);
		if ( ! $include_unnamed && 1 === count( $statements ) ) {
			return '[out:json][timeout:' . $timeout_seconds . '];' . $statements[0] . 'out body geom 501;';
		}
		return '[out:json][timeout:' . $timeout_seconds . '];(' . implode( '', $statements ) . ');out body geom 501;';
	}

	/**
	 * Retain one request in a small site/provider rolling budget.
	 *
	 * The public provider sees one hosting-server source for every editor, so a
	 * shared budget protects it across users, cards, tabs, and browser reloads.
	 * Only opaque timestamps and reservation IDs are retained; bounds and road
	 * geometry never enter the budget store.
	 *
	 * @param string $url Validated provider URL.
	 * @throws Domain_Error When the budget is full or its durable store is unavailable.
	 */
	private static function reserve_request_budget( string $url ): void {
		try {
			$reservation = Abuse_Control_Store::reserve(
				'territory-road-lookup',
				'provider:' . substr( hash( 'sha256', $url ), 0, 32 ),
				self::REQUEST_LIMIT,
				self::REQUEST_WINDOW_SECONDS,
				5,
				self::REQUEST_LOCK_TIMEOUT_SECONDS
			);
		} catch ( \Throwable ) {
			try {
				do_action( 'clm_overseer_internal_error', 'territory_road_lookup', 'request_budget_unavailable' );
			} catch ( \Throwable $observer_error ) {
				// Diagnostic observers cannot weaken the fixed client response.
				unset( $observer_error );
			}
			throw new Domain_Error( 'The road lookup service is temporarily unavailable. Try again shortly.', 503, 'road_lookup_unavailable' );
		}
		if ( false === $reservation ) {
			throw new Domain_Error( 'Too many road searches were requested. Wait one minute and try again.', 429, 'road_lookup_rate_limited' );
		}
	}

	/**
	 * Format one validated bounding box for the fixed upstream query.
	 *
	 * @param array{south:float,west:float,north:float,east:float} $bounds Validated bounds.
	 */
	private static function format_box( array $bounds ): string {
		return implode(
			',',
			array_map(
				static fn( float $coordinate ): string => number_format( $coordinate, 6, '.', '' ),
				array( $bounds['south'], $bounds['west'], $bounds['north'], $bounds['east'] )
			)
		);
	}

	/**
	 * Retain only fields used by the browser and bound every geometry list.
	 * Provider topology node IDs remain optional for compatibility, but a present
	 * list must align one-to-one with the returned geometry.
	 *
	 * @param array $elements Decoded provider elements.
	 * @phpstan-param list<mixed> $elements
	 * @return list<array{id:string,tags:array{name:string},geometry:list<array{lat:float,lon:float}>,nodeIds?:list<string>}> Sanitized ways.
	 * @throws Domain_Error When a road element or the total geometry is invalid or oversized.
	 */
	private static function sanitize_elements( array $elements ): array {
		$clean        = array();
		$node_points  = array();
		$total_points = 0;
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['tags'], $element['geometry'] ) || ! is_array( $element['tags'] ) || ! is_array( $element['geometry'] ) || ! array_is_list( $element['geometry'] ) ) {
				throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
			}
			$id = is_int( $element['id'] ?? null ) || is_string( $element['id'] ?? null ) ? (string) $element['id'] : '';
			if ( ! preg_match( '/^[1-9]\d{0,19}$/', $id ) || count( $element['geometry'] ) < 2 || count( $element['geometry'] ) > self::MAX_POINTS_PER_ROAD ) {
				throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
			}
			$name     = self::road_label( $element['tags'], $id );
			$geometry = array();
			foreach ( $element['geometry'] as $point ) {
				if ( ! is_array( $point ) || ! is_numeric( $point['lat'] ?? null ) || ! is_numeric( $point['lon'] ?? null ) ) {
					throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
				}
				$lat = (float) $point['lat'];
				$lon = (float) $point['lon'];
				if ( ! is_finite( $lat ) || ! is_finite( $lon ) || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0 ) {
					throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
				}
				$geometry[] = compact( 'lat', 'lon' );
			}
			$total_points += count( $geometry );
			if ( $total_points > self::MAX_TOTAL_POINTS ) {
				throw new Domain_Error( 'The road lookup returned too much road geometry. Draw a smaller boundary and try again.', 413, 'too_large' );
			}
			$road = array(
				'id'       => $id,
				'tags'     => array( 'name' => $name ),
				'geometry' => $geometry,
			);
			if ( array_key_exists( 'nodes', $element ) ) {
				if ( ! is_array( $element['nodes'] ) || ! array_is_list( $element['nodes'] ) || count( $element['nodes'] ) !== count( $geometry ) ) {
					throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
				}
				$node_ids = array();
				foreach ( $element['nodes'] as $node_id_value ) {
					$node_id = is_int( $node_id_value ) || is_string( $node_id_value ) ? (string) $node_id_value : '';
					if ( 1 !== preg_match( '/^[1-9]\d{0,19}$/', $node_id ) ) {
						throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
					}
					$node_ids[] = $node_id;
				}
				foreach ( $node_ids as $node_index => $node_id ) {
					$coordinate = number_format( $geometry[ $node_index ]['lat'], 7, '.', '' ) . ','
						. number_format( $geometry[ $node_index ]['lon'], 7, '.', '' );
					if ( isset( $node_points[ $node_id ] ) && $node_points[ $node_id ] !== $coordinate ) {
						throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
					}
					$node_points[ $node_id ] = $coordinate;
				}
				$road['nodeIds'] = $node_ids;
			}
			$clean[] = $road;
		}
		return $clean;
	}

	/**
	 * Keep a real OSM name or reference, otherwise provide a stable local label.
	 *
	 * Raw classification values are never copied into the response. The fixed
	 * labels let the browser save and distinguish unnamed ways without changing
	 * the minimized `{tags:{name}}` response contract.
	 *
	 * @param array<string,mixed> $tags Provider-supplied way tags.
	 * @param string              $id   Validated OSM way identifier.
	 * @return string Bounded non-empty road label.
	 * @throws Domain_Error When a tag used by the fixed query has an invalid type.
	 */
	private static function road_label( array $tags, string $id ): string {
		$name = self::optional_string_tag( $tags, 'name', 190 );
		if ( '' !== $name ) {
			return $name;
		}
		$reference = self::optional_string_tag( $tags, 'ref', 190 );
		if ( '' !== $reference ) {
			return $reference;
		}
		$highway = self::optional_string_tag( $tags, 'highway', 50 );
		$service = self::optional_string_tag( $tags, 'service', 50 );
		if ( '' === $highway ) {
			throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
		}

		$label = match ( $highway ) {
			'motorway'       => 'Unnamed motorway',
			'motorway_link'  => 'Unnamed motorway link',
			'trunk'          => 'Unnamed trunk road',
			'trunk_link'     => 'Unnamed trunk road link',
			'primary'        => 'Unnamed primary road',
			'primary_link'   => 'Unnamed primary road link',
			'secondary'      => 'Unnamed secondary road',
			'secondary_link' => 'Unnamed secondary road link',
			'tertiary'       => 'Unnamed tertiary road',
			'tertiary_link'  => 'Unnamed tertiary road link',
			'unclassified'   => 'Unnamed unclassified road',
			'residential'    => 'Unnamed residential road',
			'living_street'  => 'Unnamed living street',
			'service'        => 'alley' === $service ? 'Unnamed alley' : 'Unnamed service road',
			default          => 'Unnamed road',
		};
		return $label . ' (OSM way ' . $id . ')';
	}

	/**
	 * Read one optional provider tag without accepting arrays or objects.
	 *
	 * @param array<string,mixed> $tags       Provider-supplied tags.
	 * @param string              $key        Tag key.
	 * @param int                 $max_length Maximum retained characters.
	 * @throws Domain_Error When a present tag is not a string.
	 */
	private static function optional_string_tag( array $tags, string $key, int $max_length ): string {
		if ( ! array_key_exists( $key, $tags ) ) {
			return '';
		}
		if ( ! is_string( $tags[ $key ] ) ) {
			throw new Domain_Error( 'The road lookup service returned invalid road data. Try again.', 503, 'road_lookup_failed' );
		}
		$value = self::bounded_name( $tags[ $key ] );
		return mb_substr( $value, 0, $max_length, 'UTF-8' );
	}

	/**
	 * Keep an upstream road name within the same 190-character browser limit.
	 *
	 * @param string $name Provider-supplied road name.
	 * @return string Bounded UTF-8 road name.
	 */
	private static function bounded_name( string $name ): string {
		$name = trim( $name );
		return mb_substr( $name, 0, 190, 'UTF-8' );
	}

	/**
	 * Validate a credential-free HTTPS provider URL before server-side use.
	 *
	 * @param string $url Candidate provider URL.
	 */
	private static function valid_service_url( string $url ): bool {
		if ( '' === $url || strlen( $url ) > 500 ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}
}

<?php
/**
 * Shared 2D polygon geometry validation helpers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validates simple 2D polygons and compares normalized coordinate points. */
final class Polygon_Geometry {
	private const GEOMETRY_EPSILON = 1.0E-12;

	/**
	 * Reject repeated vertices, zero-area polygons, and crossing edges.
	 *
	 * A repeated final point that closes the ring is accepted. The persisted
	 * representation remains unchanged, while validation operates on the
	 * corresponding unique ring vertices.
	 *
	 * @param list<array{lat:float,lng:float}> $points               Normalized polygon points.
	 * @param string                           $field                Field label.
	 * @param string                           $encode_error_message Exception message when coordinate encoding fails.
	 * @throws Domain_Error When the polygon cannot be drawn as a simple area.
	 * @throws \RuntimeException When validated coordinates cannot be encoded.
	 */
	public static function assert_simple_polygon(
		array $points,
		string $field,
		string $encode_error_message = 'Validated polygon coordinates could not be encoded.'
	): void {
		$vertices = $points;
		if ( count( $vertices ) > 1 && self::points_equal( $vertices[0], $vertices[ array_key_last( $vertices ) ] ) ) {
			array_pop( $vertices );
		}

		$seen = array();
		foreach ( $vertices as $point ) {
			$key = wp_json_encode(
				array(
					0.0 === $point['lat'] ? 0.0 : $point['lat'],
					0.0 === $point['lng'] ? 0.0 : $point['lng'],
				),
				JSON_PRESERVE_ZERO_FRACTION
			);
			if ( ! is_string( $key ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message is not rendered as HTML.
				throw new \RuntimeException( $encode_error_message );
			}
			if ( isset( $seen[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $field . ' must not repeat polygon vertices.' );
			}
			$seen[ $key ] = true;
		}
		if ( count( $vertices ) < 3 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $field . ' requires at least 3 unique points.' );
		}

		$count = count( $vertices );
		for ( $first = 0; $first < $count; ++$first ) {
			$first_end = ( $first + 1 ) % $count;
			for ( $second = $first + 1; $second < $count; ++$second ) {
				$second_end = ( $second + 1 ) % $count;
				if ( $first_end === $second || $second_end === $first ) {
					continue;
				}
				if ( self::segments_intersect( $vertices[ $first ], $vertices[ $first_end ], $vertices[ $second ], $vertices[ $second_end ] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( $field . ' must not self-intersect.' );
				}
			}
		}

		$twice_area = 0.0;
		foreach ( $vertices as $index => $point ) {
			$next        = $vertices[ ( $index + 1 ) % $count ];
			$twice_area += ( $point['lng'] * $next['lat'] ) - ( $next['lng'] * $point['lat'] );
		}
		if ( abs( $twice_area ) <= self::GEOMETRY_EPSILON ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $field . ' must enclose a non-zero area.' );
		}
	}

	/**
	 * Whether two normalized coordinate points are identical.
	 *
	 * @param array{lat:float,lng:float} $first  First point.
	 * @param array{lat:float,lng:float} $second Second point.
	 */
	public static function points_equal( array $first, array $second ): bool {
		return $first['lat'] === $second['lat'] && $first['lng'] === $second['lng'];
	}

	/**
	 * Whether two closed line segments touch or cross.
	 *
	 * @param array{lat:float,lng:float} $a First segment start.
	 * @param array{lat:float,lng:float} $b First segment end.
	 * @param array{lat:float,lng:float} $c Second segment start.
	 * @param array{lat:float,lng:float} $d Second segment end.
	 */
	private static function segments_intersect( array $a, array $b, array $c, array $d ): bool {
		if (
			max( $a['lng'], $b['lng'] ) + self::GEOMETRY_EPSILON < min( $c['lng'], $d['lng'] )
			|| max( $c['lng'], $d['lng'] ) + self::GEOMETRY_EPSILON < min( $a['lng'], $b['lng'] )
			|| max( $a['lat'], $b['lat'] ) + self::GEOMETRY_EPSILON < min( $c['lat'], $d['lat'] )
			|| max( $c['lat'], $d['lat'] ) + self::GEOMETRY_EPSILON < min( $a['lat'], $b['lat'] )
		) {
			return false;
		}

		$first  = self::orientation( $a, $b, $c );
		$second = self::orientation( $a, $b, $d );
		$third  = self::orientation( $c, $d, $a );
		$fourth = self::orientation( $c, $d, $b );
		if (
			( ( $first > self::GEOMETRY_EPSILON && $second < -self::GEOMETRY_EPSILON ) || ( $first < -self::GEOMETRY_EPSILON && $second > self::GEOMETRY_EPSILON ) )
			&& ( ( $third > self::GEOMETRY_EPSILON && $fourth < -self::GEOMETRY_EPSILON ) || ( $third < -self::GEOMETRY_EPSILON && $fourth > self::GEOMETRY_EPSILON ) )
		) {
			return true;
		}

		return ( abs( $first ) <= self::GEOMETRY_EPSILON && self::point_on_segment( $a, $b, $c ) )
			|| ( abs( $second ) <= self::GEOMETRY_EPSILON && self::point_on_segment( $a, $b, $d ) )
			|| ( abs( $third ) <= self::GEOMETRY_EPSILON && self::point_on_segment( $c, $d, $a ) )
			|| ( abs( $fourth ) <= self::GEOMETRY_EPSILON && self::point_on_segment( $c, $d, $b ) );
	}

	/**
	 * Cross product used to orient three coordinate points.
	 *
	 * @param array{lat:float,lng:float} $a First point.
	 * @param array{lat:float,lng:float} $b Second point.
	 * @param array{lat:float,lng:float} $c Third point.
	 */
	private static function orientation( array $a, array $b, array $c ): float {
		return ( ( $b['lng'] - $a['lng'] ) * ( $c['lat'] - $a['lat'] ) )
			- ( ( $b['lat'] - $a['lat'] ) * ( $c['lng'] - $a['lng'] ) );
	}

	/**
	 * Whether a collinear point lies within a closed segment.
	 *
	 * @param array{lat:float,lng:float} $start Segment start.
	 * @param array{lat:float,lng:float} $end   Segment end.
	 * @param array{lat:float,lng:float} $point Candidate point.
	 */
	private static function point_on_segment( array $start, array $end, array $point ): bool {
		return $point['lng'] >= min( $start['lng'], $end['lng'] ) - self::GEOMETRY_EPSILON
			&& $point['lng'] <= max( $start['lng'], $end['lng'] ) + self::GEOMETRY_EPSILON
			&& $point['lat'] >= min( $start['lat'], $end['lat'] ) - self::GEOMETRY_EPSILON
			&& $point['lat'] <= max( $start['lat'], $end['lat'] ) + self::GEOMETRY_EPSILON;
	}
}

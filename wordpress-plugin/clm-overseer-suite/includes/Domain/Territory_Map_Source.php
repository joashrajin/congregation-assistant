<?php
/**
 * Bounded, non-persisting KML/KMZ territory source parser.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The central REST controller normalizes every bounded validation exception.
// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing,Squiz.Commenting.FunctionComment.MissingParamTag

/** Parses an uploaded master map into a transient feature reference layer. */
final class Territory_Map_Source {
	public const REST_BODY_MAX_BYTES = 16_100_000;

	private const MAX_COMPRESSED_BYTES       = 12_000_000;
	private const MAX_UNCOMPRESSED_BYTES     = 32_000_000;
	private const MAX_KML_BYTES              = 8_000_000;
	private const MAX_RESPONSE_BYTES         = 8_000_000;
	private const MAX_ARCHIVE_ENTRIES        = 256;
	private const MAX_FEATURES               = 2000;
	private const MAX_POINTS                 = 50_000;
	private const MAX_COORDINATE_BYTES       = 5_000_000;
	private const MAX_COORDINATE_TOKEN_BYTES = 128;
	private const MAX_MARKUP_TOKENS          = 50_000;
	private const MAX_PLACEMARKS             = 4000;
	private const MAX_ENTRY_RATIO            = 100;

	/**
	 * Parse a KML/KMZ data URL into named polygon and polyline features.
	 *
	 * @param array<string,mixed> $input Exact fileName/dataUrl object.
	 * @return array<string,mixed> Bounded reference features and geographic bounds.
	 */
	public static function parse( array $input ): array {
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'fileName', 'dataUrl' ), 'map source' );
		if ( ! array_key_exists( 'fileName', $input ) || ! array_key_exists( 'dataUrl', $input ) ) {
			throw new Domain_Error( 'fileName and dataUrl are required.' );
		}

		$upload = self::decode_upload( $input['fileName'], $input['dataUrl'] );
		$xml    = 'kmz' === $upload['format'] ? self::kml_from_kmz( $upload['bytes'] ) : $upload['bytes'];
		$result = self::parse_kml( $xml, $upload['format'] );
		$result = array_merge( array( 'fileName' => $upload['fileName'] ), $result );
		$json   = wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_RESPONSE_BYTES ) {
			throw new Domain_Error( 'The parsed map source is too large to return safely.', 413, 'too_large' );
		}
		Security::require_audit(
			'territory.map_source.parse',
			'territory_map_source',
			'session',
			null,
			'success',
			array(
				'format' => $upload['format'],
				'bytes'  => strlen( $upload['bytes'] ),
				'count'  => $result['featureCount'],
			)
		);
		return $result;
	}

	/**
	 * Decode one strictly typed, canonical upload data URL.
	 *
	 * @return array{fileName:string,format:'kml'|'kmz',bytes:string}
	 */
	private static function decode_upload( mixed $raw_name, mixed $raw_data_url ): array {
		if ( ! is_string( $raw_name ) || ! is_string( $raw_data_url ) ) {
			throw new Domain_Error( 'The map source upload is invalid.' );
		}
		$file_name = Input::text( $raw_name, 190, 'fileName', true );
		if ( trim( $raw_name ) !== $file_name
			|| str_contains( $file_name, '/' )
			|| str_contains( $file_name, '\\' )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $file_name )
			|| in_array( $file_name, array( '.', '..' ), true )
		) {
			throw new Domain_Error( 'fileName must be a plain KML or KMZ file name.' );
		}
		$extension = strtolower( (string) pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'kml', 'kmz' ), true ) ) {
			throw new Domain_Error( 'Only KML or KMZ map sources are supported.' );
		}

		$prefixes = 'kml' === $extension
			? array(
				'data:application/vnd.google-earth.kml+xml;base64,',
				'data:application/xml;base64,',
				'data:text/xml;base64,',
				'data:application/octet-stream;base64,',
			)
			: array(
				'data:application/vnd.google-earth.kmz;base64,',
				'data:application/zip;base64,',
				'data:application/x-zip-compressed;base64,',
				'data:application/octet-stream;base64,',
			);
		$encoded  = null;
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $raw_data_url, $prefix ) ) {
				$encoded = substr( $raw_data_url, strlen( $prefix ) );
				break;
			}
		}
		$max_upload  = 'kml' === $extension ? self::MAX_KML_BYTES : self::MAX_COMPRESSED_BYTES;
		$max_encoded = 4 * (int) ceil( $max_upload / 3 );
		if ( ! is_string( $encoded )
			|| '' === $encoded
			|| strlen( $encoded ) > $max_encoded
			|| 1 !== preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/D', $encoded )
		) {
			throw new Domain_Error( 'The map source data URL is invalid or too large.', 413, 'too_large' );
		}
		$bytes = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes a canonical, bounded upload data URL.
		if ( ! is_string( $bytes ) || base64_encode( $bytes ) !== $encoded || strlen( $bytes ) > $max_upload ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- verifies canonical upload encoding.
			throw new Domain_Error( 'The map source encoding is invalid or too large.', 413, 'too_large' );
		}
		if ( 'kmz' === $extension ) {
			if ( ! str_starts_with( $bytes, "PK\x03\x04" ) ) {
				throw new Domain_Error( 'The KMZ upload is not a valid ZIP archive.' );
			}
		} elseif ( ! self::looks_like_xml( $bytes ) ) {
			throw new Domain_Error( 'The KML upload is not XML.' );
		}
		return array(
			'fileName' => $file_name,
			'format'   => $extension,
			'bytes'    => $bytes,
		);
	}

	/** Read exactly one safe KML entry from a bounded KMZ archive. */
	private static function kml_from_kmz( string $bytes ): string {
		if ( ! class_exists( \ZipArchive::class ) ) {
			throw new \RuntimeException( 'KMZ parsing is unavailable because ZipArchive is missing.' );
		}
		$temp       = self::secure_temp_file();
		$parsed_xml = null;
		$failure    = null;
		try {
			$written = file_put_contents( $temp, $bytes, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- ZipArchive requires a bounded local file; cleanup below is mandatory and verified.
			if ( strlen( $bytes ) !== $written ) {
				throw new \RuntimeException( 'The KMZ temporary file could not be written.' );
			}
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $temp, \ZipArchive::RDONLY ) ) {
				throw new Domain_Error( 'The KMZ upload could not be opened.' );
			}
			try {
				$entry_count = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
				if ( $entry_count <= 0 || $entry_count > self::MAX_ARCHIVE_ENTRIES ) {
					throw new Domain_Error( 'The KMZ archive contains an invalid number of entries.', 413, 'too_large' );
				}
				$kml_indexes = array();
				$total_size  = 0;
				for ( $index = 0; $index < $entry_count; ++$index ) {
					$stat = $zip->statIndex( $index, \ZipArchive::FL_UNCHANGED );
					if ( ! is_array( $stat ) ) {
						throw new Domain_Error( 'The KMZ archive directory is invalid.' );
					}
					$name = (string) ( $stat['name'] ?? '' );
					self::assert_safe_archive_path( $name );
					$size      = filter_var( $stat['size'] ?? null, FILTER_VALIDATE_INT );
					$comp_size = filter_var( $stat['comp_size'] ?? null, FILTER_VALIDATE_INT );
					if ( false === $size || false === $comp_size || $size < 0 || $comp_size < 0 ) {
						throw new Domain_Error( 'The KMZ archive contains invalid entry sizes.' );
					}
					$total_size += $size;
					if ( $total_size > self::MAX_UNCOMPRESSED_BYTES
						|| ( $size > 1_000_000 && ( 0 === $comp_size || $size > $comp_size * self::MAX_ENTRY_RATIO ) )
						|| 0 !== (int) ( $stat['encryption_method'] ?? 0 )
					) {
						throw new Domain_Error( 'The KMZ archive expands beyond safe limits.', 413, 'too_large' );
					}
					$opsys      = 0;
					$attributes = 0;
					if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes )
						&& 0120000 === ( ( $attributes >> 16 ) & 0170000 )
					) {
						throw new Domain_Error( 'The KMZ archive must not contain symbolic links.' );
					}
					if ( ! str_ends_with( $name, '/' ) && 'kml' === strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
						$kml_indexes[] = $index;
					}
				}
				if ( 1 !== count( $kml_indexes ) ) {
					throw new Domain_Error( 'A KMZ archive must contain exactly one KML file.' );
				}
				$xml = $zip->getFromIndex( $kml_indexes[0], self::MAX_KML_BYTES + 1, \ZipArchive::FL_UNCHANGED );
				if ( ! is_string( $xml ) || strlen( $xml ) > self::MAX_KML_BYTES || ! self::looks_like_xml( $xml ) ) {
					throw new Domain_Error( 'The KML entry in the KMZ archive is invalid or too large.', 413, 'too_large' );
				}
				$parsed_xml = $xml;
			} finally {
				$zip->close();
			}
		} catch ( \Throwable $error ) {
			$failure = $error;
		}

		if ( file_exists( $temp ) || is_link( $temp ) ) {
			@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- failure is checked immediately without leaking a filesystem warning into JSON.
			clearstatcache( true, $temp );
		}
		$cleanup_failed = file_exists( $temp ) || is_link( $temp );
		if ( $cleanup_failed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The prior throwable is chained, not rendered; the fixed message is serialized by the REST controller.
			throw new \RuntimeException( 'The KMZ temporary file could not be removed safely.', 0, $failure );
		}
		if ( $failure instanceof \Throwable ) {
			throw $failure;
		}
		if ( ! is_string( $parsed_xml ) ) {
			throw new \RuntimeException( 'The KMZ archive did not produce a KML document.' );
		}
		return $parsed_xml;
	}

	/** Create a verified mode-0600 temporary file with fatal-safe cleanup. */
	private static function secure_temp_file(): string {
		$temp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'territory-map-source.kmz' ) : tempnam( sys_get_temp_dir(), 'clm-kmz-' );
		if ( ! is_string( $temp ) || '' === $temp ) {
			throw new \RuntimeException( 'A secure KMZ temporary file could not be created.' );
		}
		$stat = @lstat( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_lstat -- warnings become a fixed fail-closed exception.
		if ( ! is_array( $stat ) || 0100000 !== ( (int) $stat['mode'] & 0170000 ) || is_link( $temp ) ) {
			@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- best-effort cleanup before a fixed exception.
			throw new \RuntimeException( 'A secure KMZ temporary file could not be created.' );
		}
		$device = (int) $stat['dev'];
		$inode  = (int) $stat['ino'];
		register_shutdown_function(
			static function () use ( $temp, $device, $inode ): void {
				$current = @lstat( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_lstat -- shutdown cleanup must remain best effort.
				if ( is_array( $current ) && $device === (int) $current['dev'] && $inode === (int) $current['ino'] ) {
					@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- fatal-safe best-effort cleanup of the exact created inode.
				}
			}
		);
		if ( ! @chmod( $temp, 0600 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- exact private mode is verified below.
			throw new \RuntimeException( 'The KMZ temporary file could not be secured.' );
		}
		clearstatcache( true, $temp );
		$permissions = @fileperms( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- fixed exception handles inaccessible metadata.
		if ( false === $permissions || 0600 !== ( $permissions & 0777 ) ) {
			throw new \RuntimeException( 'The KMZ temporary file could not be secured.' );
		}
		return $temp;
	}

	/** Require a relative, bounded, non-traversing archive entry path. */
	private static function assert_safe_archive_path( string $name ): void {
		if ( '' === $name
			|| strlen( $name ) > 255
			|| str_starts_with( $name, '/' )
			|| str_contains( $name, '\\' )
			|| str_contains( $name, "\0" )
			|| 1 === preg_match( '/^[A-Za-z]:/', $name )
			|| in_array( '..', explode( '/', $name ), true )
		) {
			throw new Domain_Error( 'The KMZ archive contains an unsafe entry path.' );
		}
	}

	/**
	 * Parse supported geometry with namespace-independent, network-free XPath.
	 *
	 * @return array{format:string,features:list<array{name:string,type:string,coordinates:list<array{lat:float,lng:float}>}>,bounds:array{south:float,west:float,north:float,east:float},featureCount:int,pointCount:int}
	 */
	private static function parse_kml( string $xml, string $format ): array {
		if ( strlen( $xml ) > self::MAX_KML_BYTES
			|| 1 === preg_match( '/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml )
		) {
			throw new Domain_Error( 'The KML XML uses a forbidden or oversized declaration.', 413, 'too_large' );
		}
		self::assert_safe_markup_size( $xml );
		$previous = libxml_use_internal_errors( true );
		try {
			libxml_clear_errors();
			$document = simplexml_load_string( $xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA | LIBXML_COMPACT );
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors( $previous );
		}
		if ( ! $document instanceof \SimpleXMLElement || 'kml' !== strtolower( $document->getName() ) ) {
			throw new Domain_Error( 'The uploaded XML is not a valid KML document.' );
		}
		if ( self::xpath( $document, '//*[local-name()="NetworkLink"]' ) ) {
			throw new Domain_Error( 'KML NetworkLink elements are not allowed.' );
		}
		foreach ( array_merge( self::xpath( $document, '//*[local-name()="href"]' ), self::xpath( $document, '//@*[local-name()="href"]' ) ) as $href ) {
			$value = trim( (string) $href );
			if ( '' !== $value && 1 === preg_match( '#^(?:[A-Za-z][A-Za-z0-9+.-]*:|//)#', $value ) ) {
				throw new Domain_Error( 'Remote links in KML are not allowed.' );
			}
		}

		$features    = array();
		$point_count = 0;
		$bounds      = null;
		$placemarks  = self::xpath( $document, '//*[local-name()="Placemark"]' );
		foreach ( $placemarks as $placemark_index => $placemark ) {
			$name_nodes = self::xpath( $placemark, './*[local-name()="name"]' );
			$name       = isset( $name_nodes[0] ) ? Input::text( (string) $name_nodes[0], 190, 'feature name' ) : '';
			if ( '' === $name ) {
				$name = 'Feature ' . ( $placemark_index + 1 );
			}
			foreach ( self::xpath( $placemark, './/*[local-name()="Polygon"]' ) as $polygon ) {
				$nodes = self::xpath( $polygon, './*[local-name()="outerBoundaryIs"]/*[local-name()="LinearRing"]/*[local-name()="coordinates"]' );
				if ( 1 !== count( $nodes ) ) {
					throw new Domain_Error( 'Each KML polygon must have exactly one outer boundary.' );
				}
				$points = self::coordinate_list( (string) $nodes[0], 3, $point_count, $bounds );
				self::append_feature( $features, $name, 'polygon', $points );
			}
			foreach ( self::xpath( $placemark, './/*[local-name()="LineString"]' ) as $line ) {
				$nodes = self::xpath( $line, './*[local-name()="coordinates"]' );
				if ( 1 !== count( $nodes ) ) {
					throw new Domain_Error( 'Each KML line must have exactly one coordinate list.' );
				}
				$points = self::coordinate_list( (string) $nodes[0], 2, $point_count, $bounds );
				self::append_feature( $features, $name, 'polyline', $points );
			}
		}
		if ( ! $features || ! is_array( $bounds ) ) {
			throw new Domain_Error( 'No polygon or polyline features were found in the KML.', 422, 'no_features' );
		}
		return array(
			'format'       => $format,
			'features'     => $features,
			'bounds'       => $bounds,
			'featureCount' => count( $features ),
			'pointCount'   => $point_count,
		);
	}

	/** Bound markup complexity before SimpleXML materializes a full document tree. */
	private static function assert_safe_markup_size( string $xml ): void {
		if ( substr_count( $xml, '<' ) > self::MAX_MARKUP_TOKENS ) {
			throw new Domain_Error( 'The KML contains too much XML markup.', 413, 'too_large' );
		}
		self::assert_tag_count( $xml, 'Placemark', self::MAX_PLACEMARKS, 'The KML contains too many placemarks.' );
		self::assert_tag_count( $xml, '(?:Polygon|LineString)', self::MAX_FEATURES, 'The KML contains too many geometry features.' );
	}

	/** Stop a bounded local-name scan as soon as its cap is exceeded. */
	private static function assert_tag_count( string $xml, string $local_name_pattern, int $maximum, string $message ): void {
		$pattern = '/<(?:[^\s<>\/:]+:)?' . $local_name_pattern . '(?:\s|\/|>)/';
		$offset  = 0;
		$count   = 0;
		$length  = strlen( $xml );
		while ( $offset < $length && 1 === preg_match( $pattern, $xml, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			++$count;
			if ( $count > $maximum ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal call-site messages are serialized as JSON, not HTML.
				throw new Domain_Error( $message, 413, 'too_large' );
			}
			$matched = $match[0];
			$offset  = $matched[1] + strlen( $matched[0] );
		}
	}

	/**
	 * Return a verified SimpleXML XPath list.
	 *
	 * @return list<\SimpleXMLElement>
	 */
	private static function xpath( \SimpleXMLElement $node, string $query ): array {
		$result = $node->xpath( $query );
		if ( false === $result ) {
			throw new Domain_Error( 'The KML structure could not be parsed.' );
		}
		return array_values( $result );
	}

	/**
	 * Parse one whitespace-delimited KML longitude/latitude coordinate list.
	 *
	 * @param string                                                    $raw         Raw KML coordinate text.
	 * @param int                                                       $minimum     Minimum required points.
	 * @param int                                                       $point_count Running point count.
	 * @param array{south:float,west:float,north:float,east:float}|null $bounds      Running bounds.
	 * @param-out int                                                   $point_count Updated point count.
	 * @param-out array{south:float,west:float,north:float,east:float}  $bounds      Updated bounds.
	 * @return list<array{lat:float,lng:float}>
	 */
	private static function coordinate_list( string $raw, int $minimum, int &$point_count, ?array &$bounds ): array {
		if ( strlen( $raw ) > self::MAX_COORDINATE_BYTES ) {
			throw new Domain_Error( 'A KML coordinate list exceeds the safe text limit.', 413, 'too_large' );
		}
		$number = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[Ee][+-]?\d+)?';
		$points = array();
		$offset = 0;
		$length = strlen( $raw );
		while ( $offset < $length ) {
			$offset += strspn( $raw, " \t\r\n", $offset );
			if ( $offset >= $length ) {
				break;
			}
			$token_length = strcspn( $raw, " \t\r\n", $offset );
			if ( $token_length > self::MAX_COORDINATE_TOKEN_BYTES ) {
				throw new Domain_Error( 'A KML coordinate token exceeds the safe length limit.', 413, 'too_large' );
			}
			$token   = substr( $raw, $offset, $token_length );
			$offset += $token_length;
			if ( $point_count + count( $points ) >= self::MAX_POINTS ) {
				throw new Domain_Error( 'A KML feature has an invalid or oversized coordinate list.', 413, 'too_large' );
			}
			if ( 1 !== preg_match( '/^(' . $number . '),(' . $number . ')(?:,' . $number . ')?$/D', $token, $matches ) ) {
				throw new Domain_Error( 'A KML coordinate is invalid.' );
			}
			$lng = (float) $matches[1];
			$lat = (float) $matches[2];
			if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
				throw new Domain_Error( 'A KML coordinate is outside valid latitude or longitude bounds.' );
			}
			$point    = array(
				'lat' => round( $lat, 8 ),
				'lng' => round( $lng, 8 ),
			);
			$points[] = $point;
			$bounds   = self::extend_bounds( $bounds, $point );
		}
		if ( count( $points ) < $minimum ) {
			throw new Domain_Error( 'A KML feature has an invalid or oversized coordinate list.', 413, 'too_large' );
		}
		$point_count += count( $points );
		if ( null === $bounds ) {
			throw new \RuntimeException( 'Parsed KML coordinates did not produce geographic bounds.' );
		}
		return $points;
	}

	/**
	 * Append one feature while enforcing the global feature cap.
	 *
	 * @param list<array{name:string,type:string,coordinates:list<array{lat:float,lng:float}>}> $features Parsed features.
	 * @param string                                                                            $name     Feature name.
	 * @param string                                                                            $type     Geometry type.
	 * @param list<array{lat:float,lng:float}>                                                  $points   Feature points.
	 */
	private static function append_feature( array &$features, string $name, string $type, array $points ): void {
		if ( count( $features ) >= self::MAX_FEATURES ) {
			throw new Domain_Error( 'The KML contains too many features.', 413, 'too_large' );
		}
		$features[] = array(
			'name'        => $name,
			'type'        => $type,
			'coordinates' => $points,
		);
	}

	/**
	 * Expand a south/west/north/east bounds object.
	 *
	 * @param array{south:float,west:float,north:float,east:float}|null $bounds Existing bounds.
	 * @param array{lat:float,lng:float}                                $point  Point to include.
	 * @return array{south:float,west:float,north:float,east:float}
	 */
	private static function extend_bounds( ?array $bounds, array $point ): array {
		if ( null === $bounds ) {
			return array(
				'south' => $point['lat'],
				'west'  => $point['lng'],
				'north' => $point['lat'],
				'east'  => $point['lng'],
			);
		}
		$bounds['south'] = min( $bounds['south'], $point['lat'] );
		$bounds['west']  = min( $bounds['west'], $point['lng'] );
		$bounds['north'] = max( $bounds['north'], $point['lat'] );
		$bounds['east']  = max( $bounds['east'], $point['lng'] );
		return $bounds;
	}

	/** Recognize XML without permitting a binary/polyglot prefix. */
	private static function looks_like_xml( string $bytes ): bool {
		$prefix = substr( $bytes, 0, 256 );
		if ( str_starts_with( $prefix, "\xEF\xBB\xBF" ) ) {
			$prefix = substr( $prefix, 3 );
		}
		$prefix = ltrim( $prefix, "\x09\x0A\x0D\x20" );
		return str_starts_with( $prefix, '<?xml' ) || 1 === preg_match( '/^<(?:[A-Za-z_][\w.-]*:)?kml(?:\s|>)/i', $prefix );
	}
}

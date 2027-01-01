<?php
/**
 * Strict domain input normalization and validation.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Converts untrusted request values into bounded domain values. */
final class Input {
	/**
	 * Invisible characters the apps refuse (see without_invisible_marks()):
	 * C0 controls other than tab, line feed and carriage return, which the
	 * WordPress sanitizers already handle; DEL and the C1 controls; the Arabic
	 * letter mark; the left-to-right and right-to-left marks; the direction
	 * embeddings and overrides; the direction isolates; and the byte-order mark
	 * (U+FEFF), which JavaScript's trim() removes, so text kept with it would
	 * change the next time a WordPress form saves it.
	 */
	private const INVISIBLE_MARKS = '/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u';

	/** Generate a WordPress UUID. */
	public static function uuid(): string {
		return wp_generate_uuid4();
	}

	/**
	 * Validate an opaque identifier.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field label.
	 * @throws Domain_Error When the identifier is invalid.
	 */
	public static function id( mixed $value, string $field = 'id' ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value || strlen( $value ) > 64 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'Invalid %s.', $field ) );
		}
		return $value;
	}

	/**
	 * Normalize and validate single-line text without silent truncation.
	 *
	 * @param mixed  $value    Untrusted value.
	 * @param int    $max      Maximum normalized characters.
	 * @param string $field    Field label.
	 * @param bool   $required Whether an empty result is forbidden.
	 * @throws Domain_Error When the value is invalid, empty, or too long.
	 */
	public static function text( mixed $value, int $max, string $field, bool $required = false ): string {
		if ( ! is_scalar( $value ) && null !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be text.', $field ) );
		}
		$value = sanitize_text_field( self::without_invisible_marks( (string) ( $value ?? '' ), false ) );
		self::assert_max_length( $value, $max, $field );
		if ( $required && '' === $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s is required.', $field ) );
		}
		return $value;
	}

	/**
	 * Normalize and validate multiline text without silent truncation.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param int    $max   Maximum normalized characters.
	 * @param string $field Field label.
	 * @throws Domain_Error When the value is invalid or too long.
	 */
	public static function textarea( mixed $value, int $max, string $field ): string {
		if ( ! is_scalar( $value ) && null !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be text.', $field ) );
		}
		$value = sanitize_textarea_field( self::without_invisible_marks( (string) ( $value ?? '' ), true ) );
		self::assert_max_length( $value, $max, $field );
		return $value;
	}

	/**
	 * Remove the invisible characters the phone and web apps refuse.
	 *
	 * People paste these without seeing them: WhatsApp and right-to-left
	 * keyboards add direction marks and isolates, and some editors add the
	 * Unicode line and paragraph separators or control characters. WordPress
	 * keeps them, and the web apps then refuse the whole screen that shows the
	 * name or title, so they are removed before text is stored. Joiners used by
	 * some scripts and by emoji (U+200C, U+200D) stay. The same set is removed
	 * from responses in participant-web-core-v1.mjs.
	 *
	 * @param string $value     Untrusted text.
	 * @param bool   $multiline Whether line separators become line breaks.
	 * @return string Text without those characters, or '' for invalid UTF-8.
	 */
	public static function without_invisible_marks( string $value, bool $multiline ): string {
		// Line and paragraph separators, and the vertical tab and form feed that
		// Word pastes for line breaks, become a line break or a space, so the
		// words on either side stay apart.
		$value = str_replace( array( "\u{2028}", "\u{2029}", "\x0B", "\x0C" ), $multiline ? "\n" : ' ', $value );
		return (string) preg_replace( self::INVISIBLE_MARKS, '', $value );
	}

	/**
	 * Validate a bounded integer.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param int    $min   Minimum value.
	 * @param int    $max   Maximum value.
	 * @param string $field Field label.
	 * @throws Domain_Error When the value is not a bounded integer.
	 */
	public static function integer( mixed $value, int $min, int $max, string $field ): int {
		if ( is_string( $value ) && ! preg_match( '/^-?\d+$/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be an integer.', $field ) );
		}
		$value = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $value || $value < $min || $value > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be between %d and %d.', $field, $min, $max ) );
		}
		return (int) $value;
	}

	/**
	 * Validate a bounded decimal with a fixed maximum scale.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param float  $min   Minimum value.
	 * @param float  $max   Maximum value.
	 * @param int    $scale Maximum decimal places.
	 * @param string $field Field label.
	 * @throws Domain_Error When the value is not a bounded decimal.
	 */
	public static function decimal( mixed $value, float $min, float $max, int $scale, string $field ): float {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be a number.', $field ) );
		}
		$value = is_string( $value ) ? trim( $value ) : $value;
		if ( '' === $value || ! is_numeric( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be a number.', $field ) );
		}
		$number = (float) $value;
		if ( ! is_finite( $number ) || $number < $min || $number > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be between %s and %s.', $field, (string) $min, (string) $max ) );
		}
		if ( is_string( $value ) && ! preg_match( '/^-?\d+(?:\.\d{1,' . $scale . '})?$/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s may have at most %d decimal places.', $field, $scale ) );
		}
		$rounded = round( $number, $scale );
		if ( abs( $number - $rounded ) > 1e-9 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s may have at most %d decimal places.', $field, $scale ) );
		}
		return $rounded;
	}

	/**
	 * Validate a JSON-style boolean.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field label.
	 * @throws Domain_Error When the value is not boolean-compatible.
	 */
	public static function boolean( mixed $value, string $field ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 0 === $value || 1 === $value || '0' === $value || '1' === $value ) {
			return (bool) $value;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
		throw new Domain_Error( sprintf( '%s must be a boolean.', $field ) );
	}

	/**
	 * Validate a UTC calendar date.
	 *
	 * @param mixed  $value    Untrusted value.
	 * @param string $field    Field label.
	 * @param bool   $nullable Whether null and an empty string are allowed.
	 * @throws Domain_Error When the date is invalid.
	 */
	public static function date( mixed $value, string $field, bool $nullable = false ): ?string {
		if ( $nullable && ( null === $value || '' === $value ) ) {
			return null;
		}
		$value = (string) $value;
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be a valid YYYY-MM-DD date.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a string enumeration.
	 *
	 * @param mixed    $value   Untrusted value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $field   Field label.
	 * @throws Domain_Error When the value is not allowed.
	 */
	public static function enum( mixed $value, array $allowed, string $field ): string {
		$value = (string) $value;
		if ( ! in_array( $value, $allowed, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'Invalid %s.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a bounded JSON list.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param int    $max   Maximum number of items.
	 * @param string $field Field label.
	 * @return list<mixed> Normalized list.
	 * @throws Domain_Error When the value is not a bounded array.
	 */
	public static function array( mixed $value, int $max, string $field ): array {
		if ( ! is_array( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be an array.', $field ) );
		}
		if ( count( $value ) > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s has too many items.', $field ), 413, 'too_large' );
		}
		return array_values( $value );
	}

	/**
	 * Validate a JSON object representation.
	 *
	 * @param mixed $value Untrusted value.
	 * @return array<string,mixed> Object map.
	 * @throws Domain_Error When the value is not an array.
	 */
	public static function object( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new Domain_Error( 'A JSON object is required.' );
		}
		return $value;
	}

	/**
	 * Reject unknown object keys.
	 *
	 * @param array<string,mixed> $value   Object map.
	 * @param string[]            $allowed Allowed keys.
	 * @param string              $field   Object label.
	 * @throws Domain_Error When an unknown field is present.
	 */
	public static function assert_exact_keys( array $value, array $allowed, string $field = 'object' ): void {
		$unknown = array_diff( array_keys( $value ), $allowed );
		if ( $unknown ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s contains an unknown field: %s.', $field, (string) reset( $unknown ) ) );
		}
	}

	/** Return the current UTC time in database format. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * A time for a changed row that always differs from the one it replaces.
	 *
	 * The updated_at columns have whole seconds, so two saves in one second would
	 * otherwise share a version, and a save that names the version it read could
	 * not tell them apart.
	 *
	 * @param string|null $previous The updated_at being replaced; null for a new row.
	 */
	public static function now_after( ?string $previous ): string {
		$now = self::now();
		if ( null !== $previous && $now <= $previous ) {
			$time = strtotime( $previous . ' UTC' );
			$now  = gmdate( 'Y-m-d H:i:s', ( false === $time ? time() : $time ) + 1 );
		}
		return $now;
	}

	/**
	 * The updatedAt a client read before it changed a row.
	 *
	 * @param mixed $value The sent expectedUpdatedAt: that time, or null for "there was none".
	 * @throws Domain_Error When it is neither.
	 */
	public static function expected_updated_at( mixed $value ): ?string {
		if ( null !== $value && ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) ) {
			throw new Domain_Error( 'expectedUpdatedAt is invalid.' );
		}
		return $value;
	}

	/** The congregation's date today (site time), the day departure dates compare with. */
	public static function today(): string {
		return current_datetime()->format( 'Y-m-d' );
	}

	/**
	 * Require a normalized string to fit its character limit.
	 *
	 * @param string $value Normalized text.
	 * @param int    $max   Maximum number of characters.
	 * @param string $field Field label.
	 * @throws Domain_Error When the limit is exceeded.
	 */
	private static function assert_max_length( string $value, int $max, string $field ): void {
		$length = mb_strlen( $value, 'UTF-8' );
		if ( $length > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must not exceed %d characters.', $field, $max ) );
		}
	}
}

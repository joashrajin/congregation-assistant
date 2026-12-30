<?php
/**
 * Shared PDF renderer for record forms and schedule, roster and map-card exports.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render self-contained HTML layouts (S-21, S-88, S-10, S-13 and other exports) to PDF.
 *
 * Remote resources, PHP, and JavaScript stay disabled; every builder escapes
 * its own values with html() before handing markup to render().
 */
final class Form_Pdf {
	/** Checked and unchecked boxes as printed on the official forms. */
	public const BOX_CHECKED   = "\u{2611}";
	public const BOX_UNCHECKED = "\u{2610}";

	/**
	 * Confirm that the Dompdf renderer classes are loaded.
	 *
	 * @throws \RuntimeException When the PDF renderer is unavailable.
	 */
	public static function assert_available(): void {
		if ( ! class_exists( \Dompdf\Dompdf::class ) || ! class_exists( \Dompdf\Options::class ) ) {
			throw new \RuntimeException( 'The PDF renderer is unavailable.' );
		}
	}

	/**
	 * Render one HTML document to PDF bytes.
	 *
	 * @param string      $html          Complete escaped HTML document.
	 * @param string      $orientation   portrait or landscape.
	 * @param string      $default_font  Default Dompdf font family.
	 * @param string      $error_message Exception message when rendering fails.
	 * @param string|null $temp_dir      Optional explicit temporary directory for Dompdf.
	 * @return string PDF bytes.
	 * @throws \RuntimeException When the renderer is missing or output is invalid.
	 */
	public static function render(
		string $html,
		string $orientation = 'portrait',
		string $default_font = 'DejaVu Sans',
		string $error_message = 'Form PDF generation failed.',
		?string $temp_dir = null
	): string {
		self::assert_available();
		try {
			$options = new \Dompdf\Options();
			$options->setDefaultFont( $default_font );
			$options->setIsFontSubsettingEnabled( true );
			$options->setIsJavascriptEnabled( false );
			$options->setIsPhpEnabled( false );
			$options->setIsRemoteEnabled( false );
			$options->setChroot( array( dirname( __DIR__ ) ) );
			$options->setTempDir(
				null !== $temp_dir
					? $temp_dir
					: ( function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir() )
			);

			$renderer = new \Dompdf\Dompdf( $options );
			$renderer->setPaper( 'a4', 'landscape' === $orientation ? 'landscape' : 'portrait' );
			$renderer->loadHtml( $html, 'UTF-8' );
			$renderer->render();
			$bytes = $renderer->output( array( 'compress' => true ) );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is chained, not rendered.
			throw new \RuntimeException( $error_message, 0, $exception );
		}
		if ( ! is_string( $bytes ) || ! str_starts_with( $bytes, '%PDF-' ) || false === strrpos( $bytes, '%%EOF' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller-supplied error message, not rendered.
			throw new \RuntimeException( $error_message );
		}
		return $bytes;
	}

	/**
	 * Escape text for HTML element content and attributes.
	 *
	 * @param string $value Raw text.
	 */
	public static function html( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Return a printed checkbox with its label.
	 *
	 * @param bool   $checked Whether the box is ticked.
	 * @param string $label   Optional label after the box.
	 */
	public static function box( bool $checked, string $label = '' ): string {
		$mark = '<span class="box">' . ( $checked ? self::BOX_CHECKED : self::BOX_UNCHECKED ) . '</span>';
		return '' === $label ? $mark : $mark . ' ' . self::html( $label );
	}

	/**
	 * Format a stored YYYY-MM-DD date for a printed form, or return an empty string.
	 *
	 * @param mixed $value Stored date.
	 */
	public static function date( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date->format( 'j F Y' ) : '';
	}

	/**
	 * Format a number without trailing zeros, or an empty string for null.
	 *
	 * @param float|int|null $value Number.
	 */
	public static function number( float|int|null $value ): string {
		if ( null === $value ) {
			return '';
		}
		$text = number_format( (float) $value, 2, '.', '' );
		return rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * What a Remarks column prints: the credit hours first, which the printed
	 * forms have no column for, then the saved remarks as they are.
	 *
	 * @param float|int|null $credit  Credit hours, null or 0 for none.
	 * @param string         $remarks Saved remarks.
	 */
	public static function remarks_with_credit( float|int|null $credit, string $remarks ): string {
		if ( null === $credit || $credit <= 0 ) {
			return $remarks;
		}
		$text = 'Credit: ' . self::number( $credit ) . ' h';
		return '' === trim( $remarks ) ? $text : $text . '; ' . $remarks;
	}
}

<?php

declare(strict_types=1);

use CLM\OverseerSuite\Form_Pdf;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class FormPdfTest extends TestCase {
	public function test_assert_available_succeeds_when_dompdf_is_installed(): void {
		Form_Pdf::assert_available();
		$this->addToAssertionCount( 1 );
	}

	public function test_render_supports_custom_default_font_and_orientation(): void {
		$default   = Form_Pdf::render( '<!doctype html><html><body><p>Meeting schedule sample</p></body></html>' );
		$helvetica = Form_Pdf::render(
			'<!doctype html><html><body><p style="font-family: UnknownFallbackFont;">Meeting schedule sample</p></body></html>',
			'landscape',
			'Helvetica'
		);

		self::assertStringStartsWith( '%PDF-', $default );
		self::assertStringContainsString( '%%EOF', $default );
		self::assertStringContainsString( '/MediaBox [0.000 0.000 595.280 841.890]', $default );
		self::assertStringContainsString( 'DejaVuSans', $default );

		self::assertStringStartsWith( '%PDF-', $helvetica );
		self::assertStringContainsString( '%%EOF', $helvetica );
		self::assertStringContainsString( '/MediaBox [0.000 0.000 841.890 595.280]', $helvetica );
		self::assertStringContainsString( '/BaseFont /Helvetica', $helvetica );

		$pdf = ( new Parser() )->parseContent( $helvetica );
		self::assertStringContainsString( 'Meeting schedule sample', $pdf->getText() );
	}

	public function test_render_uses_custom_error_message_on_failure(): void {
		$png  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
		$html = '<!doctype html><html><body><img src="data:image/png;base64,' . $png . '" alt="" /></body></html>';

		try {
			Form_Pdf::render(
				$html,
				'portrait',
				'DejaVu Sans',
				'Custom exporter PDF generation failed.',
				"/tmp/invalid\0temp-dir"
			);
			self::fail( 'Expected Form_Pdf::render() to throw when temp_dir contains a null byte.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Custom exporter PDF generation failed.', $exception->getMessage() );
			self::assertInstanceOf( Throwable::class, $exception->getPrevious() );
		} finally {
			\Dompdf\Image\Cache::clear();
		}
	}

	public function test_render_uses_explicit_temp_directory(): void {
		$temp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clm-form-pdf-test-' . bin2hex( random_bytes( 8 ) );
		self::assertTrue( mkdir( $temp_dir, 0700 ) );

		$png  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
		$html = '<!doctype html><html><body><p>Temp dir test</p><img src="data:image/png;base64,' . $png . '" alt="" /></body></html>';

		try {
			\Dompdf\Image\Cache::clear();
			$bytes = Form_Pdf::render(
				$html,
				'portrait',
				'DejaVu Sans',
				'Temp dir PDF generation failed.',
				$temp_dir
			);

			self::assertStringStartsWith( '%PDF-', $bytes );
			self::assertStringContainsString( '%%EOF', $bytes );
			self::assertStringContainsString( '/MediaBox [0.000 0.000 595.280 841.890]', $bytes );

			$entries = array_values( array_diff( scandir( $temp_dir ) ?: array(), array( '.', '..' ) ) );
			self::assertNotEmpty( $entries, 'Expected Dompdf to materialize the data-URI image inside the explicit temp directory.' );
		} finally {
			\Dompdf\Image\Cache::clear();
			foreach ( glob( $temp_dir . DIRECTORY_SEPARATOR . '*' ) ?: array() as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
			if ( is_dir( $temp_dir ) ) {
				rmdir( $temp_dir );
			}
		}
	}
}

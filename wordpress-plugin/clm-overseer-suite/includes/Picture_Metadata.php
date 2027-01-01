<?php
/**
 * What a picture says besides its image.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A photo from a phone says where and when it was taken and with which phone,
 * and some hold a short film with sound behind the image. Everybody who reads
 * a notice gets its file, so that is blanked before the picture is saved. The
 * image itself is not touched, and neither is what is needed to show it: its
 * colours, and which side is up.
 *
 * The file keeps its length, because the apps know a file they sent by its size.
 */
final class Picture_Metadata {
	/** Chunks of a PNG that are needed to show it, besides those that start with a capital. */
	private const PNG_KEPT = array( 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'cICP', 'mDCV', 'cLLI', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT' );

	/** Chunks of a WebP that are needed to show it. */
	private const WEBP_KEPT = array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' );

	/** Exif data with one entry: which side is up, whose number comes next. */
	private const SIDE_UP = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0";

	/**
	 * The same picture without what it says besides its image. Another file comes back as it is.
	 *
	 * @param string $mime  Its type, as it was sent.
	 * @param string $bytes Its content, not checked yet.
	 * @return string As long as $bytes.
	 */
	public static function blank( string $mime, string $bytes ): string {
		$changes = match ( strtolower( trim( $mime ) ) ) {
			'image/jpeg' => self::jpeg( $bytes ),
			'image/png'  => self::png( $bytes ),
			'image/webp' => self::webp( $bytes ),
			default      => array(),
		};

		$clean = '';
		$done  = 0;
		foreach ( $changes as $at => $new ) {
			$clean .= substr( $bytes, $done, $at - $done ) . $new;
			$done   = $at + strlen( $new );
		}
		return 0 === $done ? $bytes : $clean . substr( $bytes, $done );
	}

	/**
	 * What to write over a JPEG.
	 *
	 * @param string $bytes Its content.
	 * @return \Generator<int,string> By offset, from the start to the end.
	 */
	private static function jpeg( string $bytes ): \Generator {
		$length = strlen( $bytes );
		$at     = 2;
		// As programs that show it do: go to the next marker, whatever stands before it.
		while ( true ) {
			$at = $at < $length ? strpos( $bytes, "\xFF", $at ) : false;
			if ( false === $at || $at + 4 > $length ) {
				return;
			}
			$marker = ord( $bytes[ $at + 1 ] );
			if ( 0xFF === $marker ) {
				++$at;
				continue;
			}
			if ( 0xD9 === $marker ) {
				// The image ends here. Phones put films and second pictures behind it.
				yield $at + 2 => str_repeat( "\0", $length - $at - 2 );
				return;
			}
			if ( $marker <= 0x01 || ( $marker >= 0xD0 && $marker <= 0xD8 ) ) {
				// Inside the image, or a marker without content.
				$at += 2;
				continue;
			}
			$end     = min( $length, $at + 2 + max( 2, self::number( 'n', $bytes, $at + 2 ) ) );
			$content = $at + 4;
			$blanked = ( $marker >= 0xE0 && $marker <= 0xEF ) || 0xFE === $marker;
			if ( $blanked && $end > $content && ! self::shows_a_jpeg( $marker, substr( $bytes, $content, 12 ) ) ) {
				$side = 0xE1 === $marker ? self::side_up( substr( $bytes, $content, $end - $content ) ) : '';
				yield $content => str_pad( $side, $end - $content, "\0" );
			}
			$at = $end;
		}
	}

	/**
	 * Whether a program needs this part of a JPEG to show the image.
	 *
	 * @param int    $marker Kind of part.
	 * @param string $start  Its first characters.
	 */
	private static function shows_a_jpeg( int $marker, string $start ): bool {
		return ( 0xE0 === $marker && str_starts_with( $start, "JFIF\0" ) )
			|| ( 0xE2 === $marker && str_starts_with( $start, "ICC_PROFILE\0" ) )
			|| ( 0xEE === $marker && str_starts_with( $start, 'Adobe' ) );
	}

	/**
	 * Exif data that says only which side of the photo is up. A phone that is
	 * held upright saves the image on its side, and says so here.
	 *
	 * @param string $exif What the photo came with.
	 * @return string Empty when it does not say.
	 */
	private static function side_up( string $exif ): string {
		$tiff = str_starts_with( $exif, "Exif\0\0" ) ? substr( $exif, 6 ) : '';
		$big  = str_starts_with( $tiff, "MM\0\x2A" );
		if ( strlen( $exif ) < 32 || ( ! $big && ! str_starts_with( $tiff, "II\x2A\0" ) ) ) {
			return '';
		}
		$short = $big ? 'n' : 'v';
		$list  = self::number( $big ? 'N' : 'V', $tiff, 4 );
		$count = min( 200, self::number( $short, $tiff, $list ) );
		for ( $entry = $list + 2; $count > 0; $entry += 12, --$count ) {
			if ( 0x0112 !== self::number( $short, $tiff, $entry ) ) {
				continue;
			}
			$side = self::number( $short, $tiff, $entry + 8 );
			return $side >= 2 && $side <= 8
				? self::SIDE_UP . chr( $side ) . "\0\0\0\0\0\0"
				: '';
		}
		return '';
	}

	/**
	 * How wide and high a picture is when it is drawn, the right way up.
	 *
	 * @param string $mime  Validated canonical MIME type.
	 * @param string $bytes Its content, after blank().
	 * @return array{width?:int,height?:int} Empty for a PDF, and when it does not say.
	 */
	public static function shown_size( string $mime, string $bytes ): array {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken picture says so here, and has no size then.
		$size = str_starts_with( $mime, 'image/' ) ? @getimagesizefromstring( $bytes ) : false;
		if ( ! is_array( $size ) || $size[0] < 1 || $size[1] < 1 ) {
			return array();
		}
		// As side_up() writes it. Sides 5 to 8 are the image on its side.
		$at   = strpos( substr( $bytes, 0, 65536 ), self::SIDE_UP );
		$side = false === $at ? 1 : ord( $bytes[ $at + strlen( self::SIDE_UP ) ] ?? '' );
		return $side >= 5 && $side <= 8
			? array(
				'width'  => $size[1],
				'height' => $size[0],
			)
			: array(
				'width'  => $size[0],
				'height' => $size[1],
			);
	}

	/**
	 * What to write over a PNG.
	 *
	 * @param string $bytes Its content.
	 * @return \Generator<int,string> By offset, from the start to the end.
	 */
	private static function png( string $bytes ): \Generator {
		$length = strlen( $bytes );
		$at     = 8;
		while ( $at + 12 <= $length ) {
			$size = self::number( 'N', $bytes, $at );
			$name = substr( $bytes, $at + 4, 4 );
			$next = $at + 12 + $size;
			if ( $next > $length ) {
				return;
			}
			if ( 'IEND' === $name ) {
				yield $next => str_repeat( "\0", $length - $next );
				return;
			}
			if ( 0 !== ( ord( $name[0] ) & 0x20 ) && ! in_array( $name, self::PNG_KEPT, true ) ) {
				// A name that programs pass over, with its checksum.
				$empty = 'blNk' . str_repeat( "\0", $size );
				yield $at + 4 => $empty . pack( 'N', crc32( $empty ) );
			}
			$at = $next;
		}
	}

	/**
	 * What to write over a WebP.
	 *
	 * @param string $bytes Its content.
	 * @return \Generator<int,string> By offset, from the start to the end.
	 */
	private static function webp( string $bytes ): \Generator {
		$length = strlen( $bytes );
		$end    = min( $length, 8 + self::number( 'V', $bytes, 4 ) );
		$at     = 12;
		while ( $at + 8 <= $end ) {
			$name = substr( $bytes, $at, 4 );
			$size = self::number( 'V', $bytes, $at + 4 );
			$next = min( $end, $at + 8 + $size + $size % 2 );
			if ( ! in_array( $name, self::WEBP_KEPT, true ) ) {
				yield $at => 'JUNK' . substr( $bytes, $at + 4, 4 ) . str_repeat( "\0", $next - $at - 8 );
			} elseif ( 'VP8X' === $name && $next > $at + 8 ) {
				// It says which parts follow: no Exif and no XMP any more.
				yield $at + 8 => chr( ord( $bytes[ $at + 8 ] ) & ~0x0C );
			}
			$at = $next;
		}
		if ( $end < $length ) {
			yield $end => str_repeat( "\0", $length - $end );
		}
	}

	/**
	 * A number in a file, or 0 where the file ends before it.
	 *
	 * @param string $format How it is written, as for unpack(): n, v, N or V.
	 * @param string $bytes  The file.
	 * @param int    $at     Its offset.
	 */
	private static function number( string $format, string $bytes, int $at ): int {
		$size = in_array( $format, array( 'n', 'v' ), true ) ? 2 : 4;
		return $at + $size > strlen( $bytes ) ? 0 : (int) ( unpack( $format, $bytes, $at )[1] ?? 0 );
	}
}

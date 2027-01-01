<?php

declare(strict_types=1);

use CLM\OverseerSuite\Picture_Metadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A picture on the Notice Board says nothing besides its image: not where it was taken, when, or with what. */
final class PictureMetadataTest extends TestCase {
	private const PLACE = 'PLACE 29.8587 S 31.0218 E';
	private const JPEG  = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAA0JCgsKCA0LCgsODg0PEyAVExISEyccHhcgLikxMC4pLSwzOko+MzZGNywtQFdBRkxOUlNSMj5aYVpQYEpRUk//2wBDAQ4ODhMREyYVFSZPNS01T09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT0//wAARCAAIABADASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDCrjaKK4sH9o9nN/sfP9D/2Q==';
	private const PNG   = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWM4o8RwRokBApgYkAAAK6IB34smHMAAAAAASUVORK5CYII=';
	private const WEBP  = 'UklGRkQAAABXRUJQVlA4IDgAAAAwAgCdASoEAAIAAoBCJZgCdEcAZIACzay6iAD++KtLh+qGnLRASTKTvwnb8L/gmOCamBf8AAAAAA==';

	/** @return array<string,array{0:string,1:string,2:string}> Type, the picture as a phone gives it, and what is left of it. */
	public static function pictures(): array {
		$jpeg   = substr( (string) base64_decode( self::JPEG, true ), 2 );
		$film   = "\0\0\0\x18ftypmp42" . self::PLACE . "\xFF\xD8" . $jpeg;
		$xmp    = "http://ns.adobe.com/xap/1.0/\0<x>" . self::PLACE . '</x>';
		$colour = self::part( 0xE2, "ICC_PROFILE\0\1\1colours" ) . self::part( 0xEE, "Adobe\0\x64\0\0\0\0\1" );
		$zero   = static fn ( string $text ): string => str_repeat( "\0", strlen( $text ) );
		$side   = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
		$cases  = array();
		foreach ( array( 'MM', 'II' ) as $order ) {
			$exif                                  = self::exif( 6, $order );
			$cases[ "a photo, {$order}" ]          = array(
				'image/jpeg',
				"\xFF\xD8" . self::part( 0xE1, $exif ) . self::part( 0xE1, $xmp ) . $colour . self::part( 0xED, self::PLACE ) . self::part( 0xE2, "MPF\0" . self::PLACE ) . self::part( 0xFE, self::PLACE ) . $jpeg . $film,
				"\xFF\xD8" . self::part( 0xE1, str_pad( $side, strlen( $exif ), "\0" ) ) . self::part( 0xE1, $zero( $xmp ) ) . $colour . self::part( 0xED, $zero( self::PLACE ) ) . self::part( 0xE2, $zero( 'MPF ' . self::PLACE ) ) . self::part( 0xFE, $zero( self::PLACE ) ) . $jpeg . $zero( $film ),
			);
			$exif                                  = self::exif( 1, $order );
			$cases[ "a photo upright, {$order}" ] = array( 'image/jpeg', "\xFF\xD8" . self::part( 0xE1, $exif ) . $jpeg, "\xFF\xD8" . self::part( 0xE1, $zero( $exif ) ) . $jpeg );
		}
		$png          = (string) base64_decode( self::PNG, true );
		$text         = "Location\0" . self::PLACE;
		$cases['PNG'] = array(
			'image/png',
			substr( $png, 0, 33 ) . self::chunk( 'gAMA', "\0\0\xB1\x8F" ) . self::chunk( 'tEXt', $text ) . self::chunk( 'eXIf', self::PLACE ) . substr( $png, 33 ) . self::PLACE,
			substr( $png, 0, 33 ) . self::chunk( 'gAMA', "\0\0\xB1\x8F" ) . self::chunk( 'blNk', $zero( $text ) ) . self::chunk( 'blNk', $zero( self::PLACE ) ) . substr( $png, 33 ) . $zero( self::PLACE ),
		);
		$image         = substr( (string) base64_decode( self::WEBP, true ), 12 );
		$size          = "\0\0\0\3\0\0\1\0\0";
		$riff          = static fn ( string ...$parts ): string => 'RIFF' . pack( 'V', 4 + strlen( implode( '', $parts ) ) ) . 'WEBP' . implode( '', $parts );
		$odd           = static fn ( string $name, string $text ): string => $name . pack( 'V', strlen( $text ) ) . $text . ( strlen( $text ) % 2 ? "\0" : '' );
		$cases['WebP'] = array(
			'image/webp',
			$riff( $odd( 'VP8X', "\x3E" . $size ), $image, $odd( 'EXIF', self::PLACE ), $odd( 'XMP ', self::PLACE . '!' ) ) . self::PLACE,
			$riff( $odd( 'VP8X', "\x32" . $size ), $image, $odd( 'JUNK', $zero( self::PLACE ) ), $odd( 'JUNK', $zero( self::PLACE . '!' ) ) ) . $zero( self::PLACE ),
		);
		return $cases;
	}

	#[DataProvider( 'pictures' )]
	public function test_only_the_image_is_left_and_the_file_is_as_long_as_before( string $mime, string $picture, string $left ): void {
		self::assertStringContainsString( 'image/jpeg' === $mime && ! str_contains( $picture, self::PLACE ) ? 'Exif' : self::PLACE, $picture );
		$blank = Picture_Metadata::blank( $mime, $picture );
		self::assertSame( bin2hex( $left ), bin2hex( $blank ) );
		self::assertStringNotContainsString( 'PLACE', $blank );
		self::assertSame( strlen( $picture ), strlen( $blank ) );
		self::assertSame( array_slice( (array) getimagesizefromstring( $picture ), 0, 3 ), array_slice( (array) getimagesizefromstring( $blank ), 0, 3 ) );
		self::assertSame( $blank, Picture_Metadata::blank( strtoupper( " {$mime} " ), $blank ), 'Once more changes nothing.' );
	}

	public function test_a_picture_without_any_of_it_and_a_document_stay_as_they_are(): void {
		$files = array( 'image/jpeg' => self::JPEG, 'image/png' => self::PNG, 'image/webp' => self::WEBP, 'application/pdf' => base64_encode( "%PDF-1.7\n\xFF\xE1\0\x20" . self::PLACE ) );
		foreach ( $files as $mime => $file ) {
			$bytes = (string) base64_decode( $file, true );
			self::assertSame( $bytes, Picture_Metadata::blank( $mime, $bytes ), $mime );
		}
	}

	/** Whatever is sent: no error, and never a file of another length, because it is checked only afterwards. */
	#[DataProvider( 'pictures' )]
	public function test_a_broken_picture_does_no_harm( string $mime, string $picture ): void {
		for ( $length = strlen( $picture ); $length >= 0; $length-- ) {
			$cut   = substr( $picture, 0, $length );
			$holed = substr_replace( $picture, "\xFF\xFF\xFF\xFF", $length, 4 );
			self::assertSame( $length, strlen( Picture_Metadata::blank( $mime, $cut ) ) );
			self::assertSame( strlen( $holed ), strlen( Picture_Metadata::blank( $mime, $holed ) ) );
			Picture_Metadata::shown_size( $mime, $cut );
			Picture_Metadata::shown_size( $mime, $holed );
		}
	}

	/** The apps set the room for it aside, so a photo that lies on its side has to count as upright. */
	public function test_its_size_is_that_of_the_picture_the_right_way_up(): void {
		$jpeg = (string) base64_decode( self::JPEG, true );
		$turn = static fn ( int $side ): array => Picture_Metadata::shown_size( 'image/jpeg', Picture_Metadata::blank( 'image/jpeg', "\xFF\xD8" . self::part( 0xE1, self::exif( $side, 'II' ) ) . substr( $jpeg, 2 ) ) );
		$wide = array( 'width' => 16, 'height' => 8 );
		$high = array( 'width' => 8, 'height' => 16 );
		self::assertSame( array( $wide, $wide, $wide, $high, $high, $high ), array_map( $turn, array( 1, 2, 3, 5, 6, 8 ) ) );
		self::assertSame( $wide, Picture_Metadata::shown_size( 'image/jpeg', $jpeg ) );
		self::assertSame( array( 'width' => 4, 'height' => 2 ), Picture_Metadata::shown_size( 'image/png', (string) base64_decode( self::PNG, true ) ) );
		self::assertSame( array( 'width' => 4, 'height' => 2 ), Picture_Metadata::shown_size( 'image/webp', (string) base64_decode( self::WEBP, true ) ) );
		self::assertSame( array(), Picture_Metadata::shown_size( 'application/pdf', '%PDF-1.7' ) );
	}

	/** A part of a JPEG. */
	private static function part( int $marker, string $content ): string {
		return "\xFF" . chr( $marker ) . pack( 'n', strlen( $content ) + 2 ) . $content;
	}

	/** A part of a PNG. */
	private static function chunk( string $name, string $content ): string {
		return pack( 'N', strlen( $content ) ) . $name . $content . pack( 'N', crc32( $name . $content ) );
	}

	/** What a phone writes in a photo: a description, and which side is up. */
	private static function exif( int $side, string $order ): string {
		[ $short, $long, $head ] = 'MM' === $order ? array( 'n', 'N', "MM\0\x2A" ) : array( 'v', 'V', "II\x2A\0" );
		return "Exif\0\0" . $head . pack( $long, 8 ) . pack( $short, 2 )
			. pack( $short . $short . $long . $long, 0x010E, 2, strlen( self::PLACE ), 38 )
			. pack( $short . $short . $long . $short . $short, 0x0112, 3, 1, $side, 0 )
			. pack( $long, 0 ) . self::PLACE;
	}
}

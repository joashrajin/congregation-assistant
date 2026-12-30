<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Input;
use PHPUnit\Framework\TestCase;

/**
 * Names, titles and labels must not carry the invisible characters the web
 * apps refuse: one such participant name made the whole assignment overview
 * or iPhone/iPad Schedule tab fail.
 */
final class InputInvisibleMarksTest extends TestCase {
	public function test_pasted_direction_marks_are_removed_from_single_line_text(): void {
		self::assertSame( 'Mokoena', Input::text( "Mokoena\u{200E}", 100, 'Last name' ) );
		self::assertSame( 'Roving microphone — left', Input::text( "Roving microphone — left\u{200F}", 100, 'Label' ) );
		self::assertSame( 'Trustedfdp.exe', Input::text( "Trusted\u{202E}fdp.exe", 100, 'Title' ) );
		self::assertSame( 'Isolated text', Input::text( "Isolated \u{2066}text\u{2069}", 100, 'Title' ) );
		self::assertSame( 'Arabic mark', Input::text( "Arabic\u{061C} mark", 100, 'Title' ) );
		self::assertSame( 'Nextline', Input::text( "Next\u{0085}line", 100, 'Title' ) );
		self::assertSame( 'Bell', Input::text( "Be\x07ll", 100, 'Title' ) );
		// A byte-order mark pasted at either end: JavaScript's trim() removes it,
		// so a note kept with it would change when WordPress saves the form again.
		self::assertSame( 'Back Monday', Input::text( "\u{FEFF}Back Monday\u{FEFF}", 100, 'Note' ) );
	}

	public function test_separators_keep_words_apart_in_single_line_text(): void {
		self::assertSame( 'First line Second line', Input::text( "First line\u{2028}Second line", 100, 'Title' ) );
		self::assertSame( 'Word paste', Input::text( "Word\x0Bpaste", 100, 'Title' ) );
		self::assertSame( 'Form feed', Input::text( "Form\x0Cfeed", 100, 'Title' ) );
	}

	public function test_international_text_joiners_and_emoji_are_kept(): void {
		foreach (
			array(
				'Frère André — שלום — مرحبًا',
				"می\u{200C}خواهم",
				"👨\u{200D}👩\u{200D}👧 Family",
				'Ngiyabonga “quotes”',
			) as $text
		) {
			self::assertSame( $text, Input::text( $text, 100, 'Title' ), $text );
		}
	}

	public function test_length_and_required_checks_apply_after_the_marks_are_removed(): void {
		self::assertSame( 'abcdefghij', Input::text( "abcdefghij\u{200E}", 10, 'Title' ) );

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'Title is required.' );
		Input::text( "\u{200E}\u{200F}", 10, 'Title', true );
	}

	public function test_multiline_text_turns_separators_into_line_breaks(): void {
		self::assertSame( "First\nSecond\nThird", Input::textarea( "First\u{2028}Second\x0BThird\u{200E}", 100, 'Remarks' ) );
		self::assertSame( "Keep\nlines", Input::textarea( "Keep\nlines", 100, 'Remarks' ) );
	}

	public function test_text_never_keeps_a_character_the_web_apps_refuse(): void {
		// Both web apps refuse any value matching CONTROL_PATTERN. Whatever
		// someone types, text stored through Input::text must not match it.
		foreach ( array( 'participant-web-core-v1.mjs', 'admin-web-app.mjs' ) as $asset ) {
			$pattern = $this->client_control_pattern( $asset );
			for ( $code_point = 0; $code_point <= 0xFFFF; ++$code_point ) {
				if ( $code_point >= 0xD800 && $code_point <= 0xDFFF ) {
					continue;
				}
				$character = mb_chr( $code_point, 'UTF-8' );
				if ( 1 !== preg_match( $pattern, $character ) ) {
					continue;
				}
				$stored = Input::text( 'a' . $character . 'b', 10, 'Title' );
				self::assertSame( 0, preg_match( $pattern, $stored ), sprintf( '%s refuses U+%04X, which Input::text kept.', $asset, $code_point ) );
			}
		}
	}

	public function test_the_web_apps_remove_the_same_characters_from_responses(): void {
		$core = (string) file_get_contents( dirname( __DIR__ ) . '/assets/participant-web-core-v1.mjs' );
		self::assertStringContainsString( 'const INVISIBLE_MARK_PATTERN = /[\u0000-\u0008\u000e-\u001f\u007f-\u009f\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069\ufeff]/g;', $core );
		self::assertStringContainsString( 'const SEPARATOR_MARK_PATTERN = /[\u000b\u000c\u2028\u2029]/g;', $core );

		// Every successful response passes through the cleaner before any parser sees it.
		$participant = (string) file_get_contents( dirname( __DIR__ ) . '/assets/participant-web-app.mjs' );
		$admin       = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-web-app.mjs' );
		self::assertMatchesRegularExpression( '/async function responseJson\([^)]*\) \{.*?return withoutInvisibleMarks\(payload\);\n\t\}/s', $participant );
		self::assertMatchesRegularExpression( '/async function parseJsonResponse\([^)]*\) \{.*?return withoutInvisibleMarks\(payload\);\n\t\}/s', $admin );
		self::assertSame( 1, substr_count( $participant, '.json()' ), 'The participant app decodes every JSON response in responseJson().' );
	}

	/** Translate a client CONTROL_PATTERN character class into PCRE. */
	private function client_control_pattern( string $asset ): string {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/' . $asset );
		self::assertSame( 1, preg_match( '/^const CONTROL_PATTERN = \/(\[[^\]]+\])\/;$/m', $source, $match ), $asset );
		$class = (string) preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', static fn( array $hex ): string => '\\x{' . $hex[1] . '}', $match[1] );
		return '/' . $class . '/u';
	}
}

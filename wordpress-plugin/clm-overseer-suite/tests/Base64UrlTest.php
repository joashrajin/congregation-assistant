<?php

declare(strict_types=1);

use CLM\OverseerSuite\Base64Url;
use PHPUnit\Framework\TestCase;

final class Base64UrlTest extends TestCase {
	public function test_encode_produces_unpadded_url_safe_base64(): void {
		self::assertSame('', Base64Url::encode(''));
		self::assertSame('Zg', Base64Url::encode('f'));
		self::assertSame('Zm8', Base64Url::encode('fo'));
		self::assertSame('Zm9v', Base64Url::encode('foo'));
		self::assertSame('Zm9vYmFy', Base64Url::encode('foobar'));
		// Exercises bytes whose standard base64 representation contains '+' and '/'.
		self::assertSame('-_-_', Base64Url::encode("\xfb\xff\xbf"));
		self::assertSame('-_8', Base64Url::encode("\xfb\xff"));
	}

	public function test_decode_unpadded_round_trips_valid_inputs(): void {
		$samples = array(
			'f',
			'fo',
			'foo',
			'foobar',
			"\x00",
			"\xfb\xff\xbf",
			"\xfb\xff",
			random_bytes(32),
			random_bytes(65),
		);

		foreach ($samples as $bytes) {
			$encoded = Base64Url::encode($bytes);
			self::assertStringNotContainsString('=', $encoded);
			self::assertStringNotContainsString('+', $encoded);
			self::assertStringNotContainsString('/', $encoded);
			self::assertSame($bytes, Base64Url::decode($encoded));
		}
	}

	public function test_decode_unpadded_rejects_empty_padded_invalid_alphabet_and_malformed_lengths(): void {
		// Empty string.
		self::assertFalse(Base64Url::decode(''));

		// Padding is rejected by default.
		self::assertFalse(Base64Url::decode('Zg=='));
		self::assertFalse(Base64Url::decode('Zm8='));
		self::assertFalse(Base64Url::decode('='));
		self::assertFalse(Base64Url::decode('=='));

		// Standard base64 alphabet characters and whitespace are rejected.
		self::assertFalse(Base64Url::decode('+/+/'));
		self::assertFalse(Base64Url::decode('Zm9v '));
		self::assertFalse(Base64Url::decode("Zm9v\n"));
		self::assertFalse(Base64Url::decode('Zm9v!'));

		// Malformed lengths (length mod 4 === 1) cannot decode validly.
		self::assertFalse(Base64Url::decode('A'));
		self::assertFalse(Base64Url::decode('ABCDE'));
	}

	public function test_decode_rejects_a_trailing_newline_in_both_modes(): void {
		// PCRE `$` also matches just before a final "\n", and the strict
		// base64_decode() skips whitespace, so a `$`-anchored pattern let
		// "Zm9\n" decode to 'fo' and "Zm9vYmE\n" to 'fooba'.
		$unpadded = array("Zm9\n", "Zm9vYmE\n", "-_8\n", "Zm9v\n", "Zg\n");
		foreach ($unpadded as $value) {
			self::assertFalse(Base64Url::decode($value), 'Unpadded mode accepted ' . json_encode($value));
			self::assertFalse(Base64Url::decode($value, true), 'Padded mode accepted ' . json_encode($value));
		}

		$padded = array("Zm8=\n", "Zg==\n", "Zm9vYmE=\n", "-_8=\n");
		foreach ($padded as $value) {
			self::assertFalse(Base64Url::decode($value, true), 'Padded mode accepted ' . json_encode($value));
			self::assertFalse(Base64Url::decode($value), 'Unpadded mode accepted ' . json_encode($value));
		}

		// The same values without the newline still decode.
		self::assertSame('fo', Base64Url::decode('Zm9'));
		self::assertSame('fooba', Base64Url::decode('Zm9vYmE'));
		self::assertSame('fo', Base64Url::decode('Zm8=', true));
		self::assertSame('fooba', Base64Url::decode('Zm9vYmE=', true));
	}

	public function test_decode_with_optional_padding_accepts_padded_and_unpadded_inputs(): void {
		// Unpadded inputs still succeed when padding is allowed.
		self::assertSame('f', Base64Url::decode('Zg', true));
		self::assertSame('fo', Base64Url::decode('Zm8', true));
		self::assertSame('foo', Base64Url::decode('Zm9v', true));
		self::assertSame("\xfb\xff", Base64Url::decode('-_8', true));

		// Padded inputs succeed when padding is allowed.
		self::assertSame('f', Base64Url::decode('Zg==', true));
		self::assertSame('fo', Base64Url::decode('Zm8=', true));
		self::assertSame("\xfb\xff", Base64Url::decode('-_8=', true));
	}

	public function test_decode_with_optional_padding_rejects_empty_invalid_alphabet_bad_padding_and_malformed_lengths(): void {
		// Empty and padding-only strings.
		self::assertFalse(Base64Url::decode('', true));
		self::assertFalse(Base64Url::decode('=', true));
		self::assertFalse(Base64Url::decode('==', true));

		// Excessive or embedded padding.
		self::assertFalse(Base64Url::decode('Zg===', true));
		self::assertFalse(Base64Url::decode('Zg=a', true));

		// Invalid alphabet characters and trailing newline.
		self::assertFalse(Base64Url::decode('+/==', true));
		self::assertFalse(Base64Url::decode("Zg==\n", true));
		self::assertFalse(Base64Url::decode('Zm9v!', true));

		// Malformed unpadded lengths (unpadded length mod 4 === 1).
		self::assertFalse(Base64Url::decode('A', true));
		self::assertFalse(Base64Url::decode('A=', true));
		self::assertFalse(Base64Url::decode('A==', true));
		self::assertFalse(Base64Url::decode('ABCDE', true));
	}
}

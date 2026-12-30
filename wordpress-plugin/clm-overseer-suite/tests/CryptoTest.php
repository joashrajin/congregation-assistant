<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\CryptoException;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase {
	public function test_round_trip_uses_bound_context(): void {
		$envelope = Crypto::encrypt('{"private":"value"}', 'participant.private', 'participant-1', 2);

		self::assertSame(
			'{"private":"value"}',
			Crypto::decrypt($envelope, 'participant.private', 'participant-1', 2)
		);
	}

	public function test_wrong_group_is_rejected(): void {
		$envelope = Crypto::encrypt('secret', 'emergency_record', 'record-1', 1);

		$this->expectException(CryptoException::class);
		Crypto::decrypt($envelope, 'emergency_record', 'record-1', 2);
	}

	public function test_wrong_purpose_is_rejected(): void {
		$envelope = Crypto::encrypt('secret', 'participant.private', 'record-1', 1);

		$this->expectException(CryptoException::class);
		Crypto::decrypt($envelope, 'field_service.private', 'record-1', 1);
	}

	public function test_ciphertext_tampering_is_rejected(): void {
		$envelope = json_decode(Crypto::encrypt('secret', 'talk.speaker', 'talk-1'), true, 16, JSON_THROW_ON_ERROR);
		$envelope['ct'] = ('A' === $envelope['ct'][0] ? 'B' : 'A') . substr($envelope['ct'], 1);

		$this->expectException(CryptoException::class);
		Crypto::decrypt(json_encode($envelope, JSON_THROW_ON_ERROR), 'talk.speaker', 'talk-1');
	}

	public function test_envelope_fields_with_a_trailing_newline_are_rejected(): void {
		// An 8-byte plaintext gives an 11-character ct. With "\n" appended it is
		// 12 characters, so no padding is added and the strict decoder, which
		// skips whitespace, would decode and decrypt it if the newline got past
		// the alphabet check.
		$plaintext = 'secret!!';
		foreach (array('ct', 'iv', 'tag') as $field) {
			$envelope = json_decode(Crypto::encrypt($plaintext, 'talk.speaker', 'talk-1'), true, 16, JSON_THROW_ON_ERROR);
			if ('ct' === $field) {
				self::assertSame(3, strlen($envelope['ct']) % 4);
			}
			$envelope[$field] .= "\n";

			try {
				Crypto::decrypt(json_encode($envelope, JSON_THROW_ON_ERROR), 'talk.speaker', 'talk-1');
				self::fail('An envelope whose ' . $field . ' ends in a newline was decrypted.');
			} catch (CryptoException $exception) {
				self::assertStringContainsString('invalid base64url data', $exception->getMessage());
			}
		}
	}

	public function test_unbounded_or_unsafe_key_identifier_is_rejected_before_comparison(): void {
		$envelope = json_decode(Crypto::encrypt('secret', 'talk.speaker', 'talk-1'), true, 16, JSON_THROW_ON_ERROR);
		$envelope['kid'] = str_repeat('A', 65) . "\nprovider-controlled-text";

		$this->expectException(CryptoException::class);
		$this->expectExceptionMessage('format is unsupported');
		Crypto::decrypt(json_encode($envelope, JSON_THROW_ON_ERROR), 'talk.speaker', 'talk-1');
	}

	public function test_token_hashes_are_domain_separated(): void {
		$raw = '0123456789abcdefghijklmnopqrstuvwxyz_-TOKEN';

		self::assertNotSame(Crypto::token_hash($raw, 'invite'), Crypto::token_hash($raw, 'session'));
		self::assertTrue(Crypto::token_matches($raw, Crypto::token_hash($raw, 'invite'), 'invite'));
		self::assertFalse(Crypto::token_matches($raw, Crypto::token_hash($raw, 'invite'), 'session'));
	}

	public function test_key_decoder_rejects_passphrases(): void {
		$method = new ReflectionMethod(Crypto::class, 'decode_key');

		$this->expectException(CryptoException::class);
		$method->invoke(null, 'this-is-not-random-key-material', 'TEST_KEY');
	}

	public function test_equal_cached_keys_are_rejected_by_both_access_paths(): void {
		$key = new ReflectionProperty(Crypto::class, 'key');
		$key_id = new ReflectionProperty(Crypto::class, 'key_id');
		$token_key = new ReflectionProperty(Crypto::class, 'token_key');
		$original_key = $key->getValue();
		$original_key_id = $key_id->getValue();
		$original_token_key = $token_key->getValue();
		$duplicate = str_repeat("\x7f", 32);

		try {
			$key->setValue(null, $duplicate);
			$key_id->setValue(null, 'duplicate-test-key');
			$token_key->setValue(null, $duplicate);

			try {
				Crypto::key_id();
				self::fail('The cached data-key path accepted identical key material.');
			} catch (CryptoException $exception) {
				self::assertStringContainsString('must be different', $exception->getMessage());
			}

			try {
				Crypto::token_key_material();
				self::fail('The cached token-key path accepted identical key material.');
			} catch (CryptoException $exception) {
				self::assertStringContainsString('must be different', $exception->getMessage());
			}
		} finally {
			$key->setValue(null, $original_key);
			$key_id->setValue(null, $original_key_id);
			$token_key->setValue(null, $original_token_key);
		}
	}
}

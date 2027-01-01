<?php
/**
 * Unit tests for Hall_Bridge (clm-hall-bridge/v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Tests;

use CLM\OverseerSuite\Hall_Bridge;
use PHPUnit\Framework\TestCase;

final class HallBridgeTest extends TestCase {
	public function test_validates_peer_ids(): void {
		self::assertTrue( Hall_Bridge::is_valid_peer_id( 'riverside' ) );
		self::assertTrue( Hall_Bridge::is_valid_peer_id( 'lakeside-south' ) );
		self::assertFalse( Hall_Bridge::is_valid_peer_id( 'A' ) );
		self::assertFalse( Hall_Bridge::is_valid_peer_id( 'UpperCase' ) );
		self::assertFalse( Hall_Bridge::is_valid_peer_id( '../escape' ) );
	}

	public function test_builds_sorted_path_and_query(): void {
		self::assertSame(
			'/clm-hall-bridge/v1/changes?limit=50&since=2026-12-28T00%3A00%3A00Z',
			Hall_Bridge::build_path_and_query(
				'/clm-hall-bridge/v1/changes',
				array(
					'since' => '2026-12-28T00:00:00Z',
					'limit' => '50',
				)
			)
		);
	}

	public function test_signs_and_verifies_canonical_hmac_sha256(): void {
		$secret = 'bridge-secret-value-for-test';
		$path   = '/clm-hall-bridge/v1/sync/push';
		$ts     = '1766935800';
		$nonce  = 'nonce-1234567890abcdef';
		$body   = '{"hallUid":"hall_riverside_001","hallDuties":[]}';

		$sig = Hall_Bridge::sign_request( $secret, 'POST', $path, $ts, $nonce, $body );
		self::assertTrue( Hall_Bridge::verify_signature( $secret, 'post', $path, $ts, $nonce, $body, $sig ) );
		self::assertFalse( Hall_Bridge::verify_signature( $secret, 'POST', $path, $ts, $nonce, $body . ' ', $sig ) );
		self::assertFalse( Hall_Bridge::verify_signature( 'wrong-secret', 'POST', $path, $ts, $nonce, $body, $sig ) );
		self::assertFalse( Hall_Bridge::verify_signature( $secret, 'POST', $path, $ts, $nonce, $body, 'not-hex' ) );
	}

	public function test_enforces_timestamp_skew_window(): void {
		$now = 1766935800;
		self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766935800', $now ) );
		self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766936100', $now ) );
		self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766935500', $now ) );
		self::assertFalse( Hall_Bridge::is_timestamp_fresh( '1766936101', $now ) );
		self::assertFalse( Hall_Bridge::is_timestamp_fresh( '1766935499', $now ) );
	}

	public function test_sanitizes_checklist_state_and_merges_deterministically(): void {
		$sanitized = Hall_Bridge::sanitize_checklist_state(
			array(
				's1-i1' => array(
					'status'        => 'done',
					'updatedAt'     => '2026-12-28T11:20:00Z',
					'participantId' => 'p-secret-123',
				),
				's1-i2' => array(
					'status'    => 'invalid',
					'updatedAt' => '2026-12-28T11:20:00Z',
				),
			)
		);
		self::assertSame(
			array(
				's1-i1' => array(
					'status'    => 'done',
					'updatedAt' => '2026-12-28T11:20:00Z',
				),
			),
			$sanitized
		);

		$base = array(
			's1-i1' => array(
				'status'    => 'na',
				'updatedAt' => '2026-12-28T10:00:00Z',
			),
		);
		$tie  = Hall_Bridge::merge_checklist_item( $base, 's1-i1', 'done', '2026-12-28T10:00:00Z' );
		self::assertTrue( $tie['changed'] );
		self::assertSame( 'done', $tie['state']['s1-i1']['status'] );
	}
}

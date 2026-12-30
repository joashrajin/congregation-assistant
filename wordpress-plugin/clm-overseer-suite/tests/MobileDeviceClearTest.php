<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** "Clear disconnected devices" removes only phones that can never connect again, and only ones the caller manages. */
final class MobileDeviceClearTest extends TestCase {
	private string $mobile;
	private string $routes;

	protected function setUp(): void {
		$this->mobile = (string) file_get_contents( __DIR__ . '/../includes/Mobile.php' );
		$this->routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
	}

	public function test_the_route_needs_a_fresh_administrator_and_a_browser_session(): void {
		self::assertMatchesRegularExpression(
			"#'/mobile/devices/clear-disconnected',\\s*array\\(\\s*'methods'\\s*=> 'POST',\\s*'permission_callback' => array\\( Mobile::class, 'admin_permission' \\),\\s*'callback'\\s*=> static fn\\( \\\\WP_REST_Request \\\$request \\) => Controller::run\\(\\s*static fn\\(\\) => Mobile::with_fresh_admin_access\\( static fn\\(\\): array => Mobile::clear_disconnected_devices\\(\\) \\)#",
			$this->routes
		);
		$handler = $this->handler();
		self::assertStringContainsString( 'self::require_mobile_admin();', $handler );
		self::assertStringContainsString( 'Security::require_browser_session();', $handler );
	}

	public function test_only_revoked_or_expired_devices_the_caller_manages_are_removed(): void {
		$handler = $this->handler();

		// Revoked, or the refresh credential has expired; never a device that could still connect.
		self::assertStringContainsString( 'WHERE d.revoked_at IS NOT NULL OR d.refresh_expires_at < %s', $handler );
		// No table-wide lock: each delete re-checks its own row, so connected phones never wait.
		self::assertStringNotContainsString( 'FOR UPDATE', $handler );
		self::assertStringContainsString( "'DELETE FROM %i WHERE id = %s AND (revoked_at IS NOT NULL OR refresh_expires_at < %s)'", $handler );
		self::assertStringContainsString( 'if ( 1 !== $deleted ) {', $handler );
		// More than a batch clears in steps instead of failing.
		self::assertStringNotContainsString( 'count( $rows ) > 500', $handler );
		self::assertStringContainsString( 'self::CLEAR_DISCONNECTED_BATCH', $handler );
		// The same scope rule as Disconnect: participant devices by group, administrator devices by owner or access manager.
		self::assertStringContainsString( 'self::may_manage_device_row( $row, $may_manage_participant_devices, $may_manage_all_admin_devices )', $handler );
		self::assertStringContainsString( 'Db::transaction(', $handler );
	}

	public function test_removal_takes_the_devices_credentials_with_it_and_is_audited(): void {
		$handler = $this->handler();

		self::assertStringContainsString( "Tables::name( 'mobile_request_nonces' ), array( 'device_id' => \$id )", $handler );
		self::assertStringContainsString( "Tables::name( 'mobile_refresh_tokens' ), array( 'device_id' => \$id )", $handler );
		self::assertStringContainsString( "Security::require_audit(\n\t\t\t\t\t\t'mobile.device.clear',", $handler );
		self::assertStringNotContainsString( 'mobile_pairing_grants', $handler, 'The pairing grant stays as history.' );
	}

	public function test_the_admin_screen_offers_clear_only_for_phones_that_can_never_connect(): void {
		$admin = (string) file_get_contents( __DIR__ . '/../assets/admin-app.js' );

		self::assertStringContainsString( "return ['revoked', 'expired'].includes(mobileDeviceConnectionStatus(device));", $admin );
		self::assertStringContainsString( "api('mobile/devices/clear-disconnected', { method: 'POST', body: '{}' })", $admin );
		self::assertStringContainsString( 'const clearable = connected ? 0 : model.devices.filter(mobileDeviceIsClearable).length;', $admin );
	}

	private function handler(): string {
		$start = strpos( $this->mobile, 'public static function clear_disconnected_devices(): array {' );
		$end   = strpos( $this->mobile, '/** Revoke all devices bound to a participant after deactivation or departure. */', (int) $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		return substr( $this->mobile, $start, $end - $start );
	}
}

<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Emergency;
use PHPUnit\Framework\TestCase;

/** Administrators see a family's emergency contacts, and only those, read-only on their phone. */
final class EmergencyContactsMobileTest extends TestCase {
	public function test_a_contact_is_a_name_a_phone_and_for_the_emergency_contact_a_relationship(): void {
		self::assertSame(
			array( 'name' => 'Ruth Moyo', 'phone' => '+27 82 000 0000' ),
			self::contact( ' Ruth Moyo ', '+27 82 000 0000' )
		);
		self::assertSame(
			array( 'name' => 'Thabo Moyo', 'phone' => '082 111 1111', 'relationship' => 'Brother' ),
			self::contact( 'Thabo Moyo', '082 111 1111', ' Brother ' )
		);
		self::assertSame(
			array( 'name' => 'Thabo Moyo', 'phone' => '082 111 1111', 'relationship' => null ),
			self::contact( 'Thabo Moyo', '082 111 1111', '' )
		);
		self::assertNull( self::contact( '', '  ' ), 'A record without a contact shows none.' );
		self::assertNull( self::contact( null, array( 'not', 'text' ) ), 'Malformed values never reach the phone.' );
	}

	public function test_only_contacts_leave_the_server_and_every_read_is_audited(): void {
		$domain = (string) file_get_contents( __DIR__ . '/../includes/Domain/Emergency.php' );
		$start  = strpos( $domain, 'public static function mobile_contacts(' );
		$end    = strpos( $domain, 'private static function mobile_contact(', (int) $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$handler = substr( $domain, $start, $end - $start );

		self::assertStringContainsString( "Security::require_group( \$group_id, 'clm_view_emergency' );", $handler );
		self::assertStringContainsString( "Security::require_audit( 'mobile.emergency.contacts', 'emergency_family', \$id, \$group_id", $handler );
		self::assertStringContainsString( 'deleted_at IS NULL', $handler, 'A record waiting for deletion is not shown.' );
		self::assertStringNotContainsString( 'require_browser_session', $handler, 'The signed phone request replaces the browser session.' );
		foreach ( array( 'contactEmail', 'currentAddress', 'emergencyContactEmail', 'emergencyAddress', 'additionalNotes' ) as $private ) {
			self::assertStringNotContainsString( $private, $handler, "$private stays in WordPress." );
		}
	}

	public function test_the_route_and_the_app_agree_on_the_shape(): void {
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
		$codec  = (string) file_get_contents( __DIR__ . '/../../../android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt' );
		$client = (string) file_get_contents( __DIR__ . '/../../../android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );

		self::assertMatchesRegularExpression(
			"#'/emergency-families/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/contacts',\\s*'GET',\\s*'emergency:read',#",
			$routes
		);
		self::assertStringContainsString( '"/clm-mobile/v1/emergency-families/$familyId/contacts"', $client );
		foreach ( array( '"familyId"', '"familyName"', '"household"', '"emergency"', '"name"', '"phone"', '"relationship"' ) as $key ) {
			self::assertStringContainsString( $key, $codec );
		}
	}

	/** @return array<string,?string>|null */
	private static function contact( mixed $name, mixed $phone, mixed $relationship = null ): ?array {
		return ( new ReflectionMethod( Emergency::class, 'mobile_contact' ) )->invoke( null, $name, $phone, $relationship );
	}
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A connect link goes out as the link and "It expires in 24 hours.", from the phone's
 * share sheet and from WordPress's Copy link. That sentence must stay true: a change
 * to the link's lifetime needs the message changed with it.
 */
final class ConnectLinkMessageContractTest extends TestCase {
	public function test_the_message_says_how_long_a_connect_link_lasts(): void {
		$plugin = dirname( __DIR__ );
		$mobile = (string) file_get_contents( $plugin . '/includes/Mobile.php' );
		self::assertSame( 1, preg_match( '/private const CONNECT_LINK_TTL = (\d+);/', $mobile, $ttl ), 'The connect link lifetime moved; update this contract test.' );
		self::assertSame( 24 * 3600, (int) $ttl[1], 'Connect links no longer last 24 hours: change the message the phone and WordPress send.' );

		$kotlin = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/ui/screens/ConnectLinksScreen.kt' );
		self::assertStringContainsString( 'internal const val CONNECT_LINK_EXPIRY_TEXT = "It expires in 24 hours."', $kotlin );
		self::assertStringContainsString( '"${link.url}\n\n$CONNECT_LINK_EXPIRY_TEXT"', $kotlin );

		$admin = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		self::assertStringContainsString( 'return `${url}\n\nIt expires in 24 hours.`;', $admin );
		self::assertStringContainsString( 'await window.navigator.clipboard.writeText(message);', $admin );
	}
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Notices that wait for approval in the WordPress console (assets/admin-app.js),
 * tied to the page flag, the routes and the answer WordPress really has. What
 * the page does with them is in admin-notice-board.node-test.mjs.
 */
final class NoticeApprovalAdminUiTest extends TestCase {
	private string $script;
	private string $plugin;

	protected function setUp(): void {
		$this->plugin = dirname( __DIR__ );
		$this->script = (string) file_get_contents( $this->plugin . '/assets/admin-app.js' );
	}

	public function test_the_overview_and_the_notice_board_follow_who_approves_in_wordpress(): void {
		$admin = (string) file_get_contents( $this->plugin . '/includes/Admin.php' );
		self::assertStringContainsString( 'return config.canApproveNotices === true;', $this->script );
		self::assertMatchesRegularExpression( "/'canApproveNotices'\s*=> \\\$can_approve_notices,/", $admin );
		self::assertMatchesRegularExpression( '/\$can_approve_notices\s*= Domain\\\\Announcements::can_send\( \$user \);/', $admin );

		$console = (string) file_get_contents( $this->plugin . '/includes/Domain/Announcements.php' );
		foreach ( array( 'canPost', 'proposals' ) as $key ) {
			self::assertMatchesRegularExpression( "/'{$key}'\s*=> /", $console );
			self::assertStringContainsString( "state.{$key}", $this->script );
		}
	}

	public function test_the_page_calls_the_routes_wordpress_has(): void {
		$routes = (string) file_get_contents( $this->plugin . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "api('announcements/proposals', { method: 'POST'", $this->script );
		self::assertStringContainsString( "'/announcements/proposals',", $routes );
		self::assertStringContainsString( "api(`announcements/proposals/\${encodeURIComponent(item.id)}/\${action}`, { method: 'POST'", $this->script );
		self::assertStringContainsString( "sendAnswer(item, 'approve', ", $this->script );
		self::assertStringContainsString( "sendAnswer(item, 'decline', ", $this->script );
		self::assertStringContainsString( "api(`announcements/proposals/\${encodeURIComponent(item.id)}/withdraw`, { method: 'POST'", $this->script );
		foreach ( array( 'approve', 'decline', 'withdraw' ) as $answer ) {
			self::assertStringContainsString( "'/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/{$answer}',", $routes );
		}
	}

	public function test_the_page_no_longer_says_that_the_service_overseer_posts(): void {
		self::assertStringContainsString( 'Only the Coordinator and Secretary can post here.', $this->script );
		self::assertStringNotContainsString( 'Secretary and Service Overseer can post', $this->script );
	}
}

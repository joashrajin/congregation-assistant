<?php
/**
 * Group-builder REST route contract regression coverage.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Ensures destructive draft requests remain optimistic and explicit. */
final class GroupBuilderRouteContractTest extends TestCase {
	/** A save must forward both draft and current-membership preconditions. */
	public function test_save_route_requires_the_live_membership_revision(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source fixture.
		$start  = strpos( $routes, "'/groups/builder',\n\t\t\t'PUT'" );
		$end    = strpos( $routes, "'/groups/builder/push'", false === $start ? 0 : $start );

		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$save_route = substr( $routes, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString(
			"Controller::body( \$r, array( 'assignments', 'leadership', 'retiredGroupIds', 'expectedVersion', 'expectedLiveRevision' ), 524288 )",
			$save_route
		);
	}

	/** Leadership changes and group retirements require distinct push confirmations. */
	public function test_push_route_forwards_the_destructive_confirmations(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source fixture.
		$start  = strpos( $routes, "'/groups/builder/push'" );
		$end    = strpos( $routes, "'/groups/builder',\n\t\t\t'DELETE'", false === $start ? 0 : $start );

		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$push_route = substr( $routes, (int) $start, (int) $end - (int) $start );
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'expectedVersion', 'confirm', 'applyLeadership', 'applyRetirements' ), 4096 )",
			$push_route
		);
	}

	/** The shared draft cannot be discarded through an unversioned request. */
	public function test_discard_route_requires_the_versioned_confirmation_body(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source fixture.
		$start  = strpos( $routes, "'/groups/builder',\n\t\t\t'DELETE'" );
		$end    = strpos( $routes, "self::route( '/groups', 'POST'", false === $start ? 0 : $start );

		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$discard_route = substr( $routes, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( 'Group_Builder::discard(', $discard_route );
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'expectedVersion', 'confirm' ), 4096 )",
			$discard_route
		);
	}
}

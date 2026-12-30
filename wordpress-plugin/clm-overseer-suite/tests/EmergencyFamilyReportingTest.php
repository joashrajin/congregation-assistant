<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Emergency;
use PHPUnit\Framework\TestCase;

/** "Can send reports for this family": who may grant it, and what it grants. */
final class EmergencyFamilyReportingTest extends TestCase {
	public function test_only_edits_that_grant_new_reporting_need_field_service_access(): void {
		$parent_reports = array(
			'parent' => true,
			'child'  => false,
		);

		self::assertTrue( self::grants( array( 'parent' => true, 'child' => false ), array( 'parent' => false, 'child' => false ) ), 'Ticking a member grants.' );
		self::assertTrue( self::grants( $parent_reports + array( 'baby' => false ), $parent_reports ), 'A new member in a family where someone reports is a new grant.' );
		self::assertTrue( self::grants( array( 'parent' => true, 'baby' => false ), $parent_reports ), 'Swapping one member for another is still a new grant.' );

		self::assertFalse( self::grants( $parent_reports, $parent_reports ), 'An unchanged family grants nothing.' );
		self::assertFalse( self::grants( array( 'parent' => false, 'child' => false ), $parent_reports ), 'Unticking only removes.' );
		self::assertFalse( self::grants( array( 'parent' => true ), $parent_reports ), 'Removing a member only removes.' );
		self::assertFalse( self::grants( array( 'child' => false ), $parent_reports ), 'Removing the reporter only removes.' );
		self::assertFalse( self::grants( array( 'parent' => false, 'child' => false, 'baby' => false ), array( 'parent' => false, 'child' => false ) ), 'New members of a family where no one reports grant nothing.' );
		self::assertFalse( self::grants( array( 'parent' => true ), array( 'parent' => false ) ), 'A family of one has no one to report for.' );
	}

	public function test_family_members_store_and_return_the_choice_behind_a_field_service_check(): void {
		$source = (string) file_get_contents( __DIR__ . '/../includes/Domain/Emergency.php' );

		self::assertStringContainsString( "array( 'participantId', 'relationship', 'isPrimaryContact', 'canReportForFamily' )", $source );
		self::assertStringContainsString( "'can_report_for_family' => (int) \$can_report", $source );
		self::assertStringContainsString( "'canReportForFamily' => (bool) ( \$m['can_report_for_family'] ?? false )", $source );
		self::assertMatchesRegularExpression(
			"/if \\( self::grants_new_reporting\\( \\\$requested_reporting, \\\$stored_reporting \\) \\) \\{\\s*Security::require_group\\( \\\$group_id, 'clm_manage_field_service' \\);/",
			$source
		);
		// A screen that predates the choice keeps what is stored rather than clearing it.
		self::assertStringContainsString( ": ( \$stored_reporting[ \$participant_id ] ?? false );", $source );
	}

	public function test_schema_and_family_editor_carry_the_choice(): void {
		$installer = (string) file_get_contents( __DIR__ . '/../src/Installer.php' );
		$admin     = (string) file_get_contents( __DIR__ . '/../assets/admin-app.js' );

		self::assertStringContainsString( 'can_report_for_family tinyint(1) unsigned NOT NULL DEFAULT 0,', $installer );
		self::assertStringContainsString( 'canReportForFamily: control.reports.checked', $admin );
		self::assertStringContainsString( 'Can send reports', $admin );
	}

	/**
	 * @param array<string,bool> $requested
	 * @param array<string,bool> $stored
	 */
	private static function grants( array $requested, array $stored ): bool {
		return (bool) ( new ReflectionMethod( Emergency::class, 'grants_new_reporting' ) )->invoke( null, $requested, $stored );
	}
}

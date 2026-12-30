<?php
/**
 * Tests for the congregation-configured support-role facade.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Support_Roles;
use PHPUnit\Framework\TestCase;

/** Verify support-role configuration is applied without losing legacy IDs. */
final class SupportRolesConfigurationTest extends TestCase {
	/** Restore the default test profile after each assertion. */
	protected function tearDown(): void {
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	/** Enabled configuration controls labels while omitted legacy IDs remain disabled. */
	public function test_facade_exposes_only_enabled_configured_roles_and_retains_legacy_ids_disabled(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles'         => $this->configured_roles(),
			'supportSectionLabels' => array(
				'security' => 'Welcome team',
				'sound'    => 'Production team',
			),
		);

		self::assertSame(
			array(
				'welcomehost'   => 'Welcome host',
				'soundControl1' => 'AV lead',
			),
			Support_Roles::enabled_labels()
		);
		self::assertFalse( Support_Roles::is_enabled( 'hallAttendant' ) );
		self::assertFalse( Support_Roles::is_enabled( 'platform' ) );
		self::assertSame( 'Entry attendant', Support_Roles::definition( 'hallAttendant' )['label'] );
		self::assertSame( 'Platform', Support_Roles::definition( 'platform' )['label'] );
		self::assertFalse( Support_Roles::definition( 'platform' )['enabled'] );

		$sections = Support_Roles::digest_sections();
		self::assertSame( 'Welcome team', $sections['security']['label'] );
		self::assertSame( 'Production team', $sections['sound']['label'] );
		self::assertSame( array( 'welcomehost' => 'Welcome host' ), $sections['security']['roles'] );
		self::assertSame( array( 'soundControl1' => 'AV lead' ), $sections['sound']['roles'] );
		$historical_sections = Support_Roles::digest_sections( array( 'hallAttendant' ) );
		self::assertSame(
			array(
				'hallAttendant' => 'Entry attendant (disabled)',
				'welcomehost'   => 'Welcome host',
			),
			$historical_sections['security']['roles']
		);
		self::assertSame(
			array(
				'welcomehost'   => 'Welcome host',
				'soundControl1' => 'AV lead',
				'hallAttendant' => 'Entry attendant (disabled)',
				'removedRole'   => 'removedRole (disabled)',
			),
			Support_Roles::roster_labels( array( 'hallAttendant', 'removedRole' ) )
		);
		self::assertSame( 4, Support_Roles::max_cooldown_weeks() );
	}

	/** Meeting scope and stable stored IDs support portable conflict checks and clearing. */
	public function test_facade_uses_scope_and_preserves_stable_clear_identifiers(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => $this->configured_roles(),
		);

		self::assertTrue( Support_Roles::applies_to( 'welcomehost', 'midweek' ) );
		self::assertFalse( Support_Roles::applies_to( 'welcomehost', 'weekend' ) );
		self::assertTrue( Support_Roles::applies_to( 'soundControl1', 'weekend' ) );
		self::assertContains( 'hallAttendant', Support_Roles::applicable_stored_ids( 'weekend' ) );
		self::assertSame( 'removedCustomRole', Support_Roles::stored_id( 'removedCustomRole' ) );

		$this->expectException( Domain_Error::class );
		Support_Roles::stored_id( '../invalid' );
	}

	/** Custom IDs are lowercase while shipped and historical stored IDs retain their exact case. */
	public function test_profile_rejects_case_collisions_and_reserves_shipped_role_ids(): void {
		$roles = $this->configured_roles();
		self::assertSame( $roles, Congregation_Profile::validate( 'supportRoles', $roles ) );

		$mixed_custom                = $roles;
		$mixed_custom['welcomeHost'] = $mixed_custom['welcomehost'];
		unset( $mixed_custom['welcomehost'] );
		$this->assert_role_config_rejected( $mixed_custom, 'lowercase' );

		$case_variant                  = $roles;
		$case_variant['soundcontrol1'] = $case_variant['soundControl1'];
		$this->assert_role_config_rejected( $case_variant, 'letter case' );
	}

	/**
	 * Assert one support-role profile is rejected with the expected diagnostic.
	 *
	 * @param array<string,array<string,mixed>> $roles Candidate roles.
	 * @param string                            $message Expected diagnostic fragment.
	 */
	private function assert_role_config_rejected( array $roles, string $message ): void {
		try {
			Congregation_Profile::validate( 'supportRoles', $roles );
			self::fail( 'Expected the case-ambiguous support-role profile to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertStringContainsString( $message, $error->getMessage() );
		}
	}

	/**
	 * Build a portable non-default support-role configuration.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function configured_roles(): array {
		return array(
			'hallAttendant' => array(
				'label'         => 'Entry attendant',
				'enabled'       => false,
				'approvalField' => 'is_approved_hall_attendant',
				'kind'          => 'hall',
				'section'       => 'security',
				'genders'       => array( 'M', 'F' ),
				'meetingScope'  => 'both',
				'cooldownWeeks' => 1,
			),
			'welcomehost'   => array(
				'label'         => 'Welcome host',
				'enabled'       => true,
				'approvalField' => 'is_approved_hall_attendant',
				'kind'          => 'hospitality',
				'section'       => 'security',
				'genders'       => array( 'F' ),
				'meetingScope'  => 'midweek',
				'cooldownWeeks' => 4,
			),
			'soundControl1' => array(
				'label'         => 'AV lead',
				'enabled'       => true,
				'approvalField' => 'is_approved_sound_control',
				'kind'          => 'audio',
				'section'       => 'sound',
				'genders'       => array( 'M', 'F' ),
				'meetingScope'  => 'weekend',
				'cooldownWeeks' => 0,
			),
		);
	}
}

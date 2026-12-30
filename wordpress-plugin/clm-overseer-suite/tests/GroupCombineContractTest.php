<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Group_Combine_Reassignment;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Roster;
use PHPUnit\Framework\TestCase;

final class GroupCombineContractTest extends TestCase {
	public function test_combine_route_is_exactly_bounded_and_access_managed(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );

		self::assertStringContainsString( "'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/combine'", $routes );
		self::assertMatchesRegularExpression(
			"/'targetPublicId', 'confirmed', 'expectedSourceUpdatedAt', 'expectedTargetUpdatedAt'/",
			$routes
		);
		self::assertMatchesRegularExpression(
			"#'/groups/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/combine',[\\s\\S]{0,100}'POST',[\\s\\S]{0,100}'clm_manage_access'#",
			$routes
		);
		self::assertStringContainsString(
			"array( 'label', 'active', 'overseerParticipantId', 'assistantParticipantId', 'expectedUpdatedAt', 'expectedOverseerParticipantId', 'expectedAssistantParticipantId', 'expectedActive' )",
			$routes
		);
	}

	public function test_combine_rewraps_every_supported_group_bound_ciphertext(): void {
		$source = self::method_source( Groups::class, 'move_group_owned_records' )
			. self::method_source( Groups::class, 'move_allocation_cycles' );

		foreach (
			array(
				'participant.private',
				'field_service.private',
				'emergency.family',
				'emergency_record',
				'emergency_deletion_request',
				'territory.allocation_cycle.progress',
			) as $purpose
		) {
			self::assertStringContainsString( "'$purpose'", $source );
		}
		self::assertStringContainsString( 'self::move_territories(', $source );
		self::assertStringContainsString( 'self::move_allocation_cycles(', $source );
		self::assertStringContainsString( 'self::move_service_schedule_assignments(', $source );
		self::assertStringContainsString( 'self::move_service_schedule_revisions(', $source );
	}

	public function test_combine_is_confirmed_serialized_audited_and_fail_closed(): void {
		$combine = self::method_source( Groups::class, 'combine' );
		$guard   = self::method_source( Groups::class, 'assert_combine_supported' );

		self::assertStringContainsString( "array_key_exists( 'confirmed', \$input )", $combine );
		self::assertStringContainsString( 'Access::with_provisioning_lock(', $combine );
		self::assertStringContainsString( 'Support_Digest_Lock::with(', $combine );
		self::assertStringContainsString( 'Db::transaction(', $combine );
		self::assertStringContainsString( "'merged_into_group_id'", $combine );
		self::assertSame( 2, substr_count( $combine, "'group.combine'" ) + substr_count( $combine, '$groups_touched as $audit_group_id' ) );
		self::assertStringContainsString( 'revoke_source_scopes(', $combine );
		self::assertStringContainsString( 'revoke_combine_mobile_bindings( $moved_people, $affected_users, $now )', $combine );
		self::assertStringNotContainsString( 'Mobile::revoke_user_devices( $user_id )', $combine );
		self::assertStringContainsString( 'report_combine_cleanup_failure(', $combine );
		self::assertStringContainsString( 'WP_Session_Tokens::get_instance( $user_id )->destroy_all()', $combine );
		self::assertStringContainsString( "'group'   => \$result_group", $combine );
		self::assertStringNotContainsString( 'by_public_id( $target_public_id', $combine );
		self::assertStringContainsString( "array( 'private_media', 'privacy_requests' )", $guard );
		self::assertStringContainsString( 'territory_number_conflict', $guard );
		self::assertStringNotContainsString( 'audit_log', $combine );
	}

	public function test_combine_locks_and_exactly_revokes_bounded_mobile_and_high_cardinality_collections(): void {
		$mobile = self::method_source( Groups::class, 'revoke_combine_mobile_bindings' );
		$territoryResponsibility = self::method_source( Groups::class, 'move_territory_allocation_responsibility' );
		$serviceRevisions = self::method_source( Groups::class, 'move_service_schedule_revisions' );

		self::assertSame( 2, substr_count( $mobile, 'LIMIT %d FOR UPDATE' ) );
		self::assertStringContainsString( 'count( $grant_rows ) !== $revoked_grants', $mobile );
		self::assertStringContainsString( 'count( $device_rows ) !== $revoked_devices', $mobile );
		self::assertStringContainsString( 'allocation_group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE', $territoryResponsibility );
		self::assertStringContainsString( 'count( $rows ) !== $moved', $territoryResponsibility );
		self::assertStringContainsString( 'WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE', $serviceRevisions );
		self::assertStringContainsString( 'count( $source_rows ) !== $moved', $serviceRevisions );
	}

	public function test_combine_reassigns_and_reauthenticates_meeting_and_support_history(): void {
		$mover   = self::method_source( Groups::class, 'move_group_owned_records' );
		$meeting = self::method_source( Schedule::class, 'reassign_group_ownership_for_combine' );
		$support = self::method_source( Support_Roster::class, 'reassign_group_ownership_for_combine' );
		$helper  = self::method_source( Group_Combine_Reassignment::class, 'reassign_ownership' );

		self::assertStringContainsString( 'Schedule::reassign_group_ownership_for_combine(', $mover );
		self::assertStringContainsString( 'Support_Roster::reassign_group_ownership_for_combine(', $mover );
		self::assertStringContainsString( 'Group_Combine_Reassignment::reassign_ownership(', $meeting );
		self::assertStringContainsString( 'Group_Combine_Reassignment::reassign_ownership(', $support );
		self::assertSame( 2, substr_count( $helper, 'ORDER BY BINARY id LIMIT %d FOR UPDATE' ) );
		self::assertStringContainsString( 'SELECT DISTINCT revision_id', $helper );
		self::assertStringContainsString( "'state_token'", $helper );
		self::assertStringContainsString( 'count( $source_detail_ids )', $helper );
	}

	public function test_hidden_group_identity_is_excluded_from_live_collections(): void {
		$file = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' );

		self::assertStringContainsString( 'deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id', $file );
		self::assertStringContainsString( 'active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $file );
		self::assertStringContainsString( 'public_id = %s AND deleted_at IS NULL AND merged_into_group_id IS NULL', $file );
	}

	private static function method_source( string $class, string $method ): string {
		$reflection = new ReflectionMethod( $class, $method );
		$lines      = file( (string) $reflection->getFileName() );
		self::assertIsArray( $lines );
		return implode(
			'',
			array_slice(
				$lines,
				$reflection->getStartLine() - 1,
				$reflection->getEndLine() - $reflection->getStartLine() + 1
			)
		);
	}
}

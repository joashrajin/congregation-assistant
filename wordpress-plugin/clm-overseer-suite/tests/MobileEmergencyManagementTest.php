<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Mobile_Routes;
use PHPUnit\Framework\TestCase;

/** Fake WPDB for full emergency mobile management tests without a browser session. */
final class MobileEmergencyWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;

	/** @var array<int,list<int>> */
	public array $user_groups = array();
	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,?string> */
	public array $devices = array();
	/** @var array<string,array<string,mixed>> */
	public array $families = array();
	/** @var array<string,array<string,mixed>> */
	public array $family_members = array();
	/** @var array<string,array<string,mixed>> */
	public array $records = array();
	/** @var array<string,array<string,mixed>> */
	public array $invites = array();
	/** @var array<string,array<string,mixed>> */
	public array $deletion_requests = array();
	/** @var list<array<string,mixed>> */
	public array $audit_rows = array();
	/** @var list<string> */
	private array $queue = array();

	public function prepare( string $query, mixed ...$args ): string {
		$i = 0;
		$this->queue[] = (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function ( array $match ) use ( $args, &$i ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $i++ ] ?? '';
				return match ( $match[0] ) {
					'%i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace( "'", "''", (string) $value ) . "'",
				};
			},
			$query
		);
		return end( $this->queue );
	}

	public function get_var( string $query ): mixed {
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_invites`' ) ) {
			return null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_participants`' ) && 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
			return isset( $this->participants[ $m[1] ] ) ? (string) $this->participants[ $m[1] ]['group_id'] : null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_groups`' ) ) {
			if ( 1 === preg_match( '/id = (\d+)/', $query, $m ) ) {
				$gid = (int) $m[1];
				return isset( $this->groups[ $gid ] ) && 1 === (int) $this->groups[ $gid ]['active'] ? $gid : null;
			}
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_records`' ) || str_contains( $query, 'FROM `wp_clm_emergency_deletion_requests`' ) ) {
			if ( 1 === preg_match( "/family_id = '([^']+)'/", $query, $m ) ) {
				$fid  = $m[1];
				$pool = str_contains( $query, 'records' ) ? $this->records : $this->deletion_requests;
				foreach ( $pool as $row ) {
					if ( (string) ( $row['family_id'] ?? '' ) === $fid ) {
						return $row['id'];
					}
				}
			}
		}
		return null;
	}

	/** @return array<int,mixed> */
	public function get_col( string $query ): array {
		if ( str_contains( $query, 'FROM `wp_clm_overseer_groups`' ) && 1 === preg_match( '/user_id = (\d+)/', $query, $m ) ) {
			return $this->user_groups[ (int) $m[1] ] ?? array();
		}
		if ( str_contains( $query, 'FROM `wp_clm_groups`' ) ) {
			$ids = array();
			foreach ( $this->groups as $id => $row ) {
				if ( 1 === (int) ( $row['active'] ?? 0 ) ) {
					$ids[] = (int) $id;
				}
			}
			return $ids;
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		if ( str_contains( $query, 'FROM `wp_clm_groups`' ) ) {
			return array_values( $this->groups );
		}
		if ( str_contains( $query, 'FROM `wp_clm_participants`' ) ) {
			if ( 1 === preg_match_all( "/'([^']+)'/", $query, $m ) && str_contains( $query, 'WHERE id IN' ) ) {
				return array_values( array_intersect_key( $this->participants, array_flip( $m[1] ) ) );
			}
			return array_values( $this->participants );
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_families` f' ) ) {
			$out = array();
			foreach ( $this->families as $fam ) {
				$fid = (string) $fam['id'];
				$mc  = 0;
				foreach ( $this->family_members as $m ) {
					if ( $m['family_id'] === $fid ) {
						++$mc;
					}
				}
				$rup = null;
				foreach ( $this->records as $rec ) {
					if ( $rec['family_id'] === $fid ) {
						$rup = $rec['updated_at'];
					}
				}
				$inv = 0;
				foreach ( $this->invites as $i ) {
					if ( $i['family_id'] === $fid && 0 === (int) $i['disabled'] ) {
						$inv = 1;
					}
				}
				$out[] = $fam + array(
					'member_count'      => $mc,
					'record_updated_at' => $rup,
					'has_active_invite' => $inv,
				);
			}
			return $out;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_family_members` m INNER JOIN' ) && 1 === preg_match( "/family_id = '([^']+)'/", $query, $m ) ) {
			$out = array();
			foreach ( $this->family_members as $row ) {
				if ( $row['family_id'] === $m[1] ) {
					$p     = $this->participants[ (string) $row['participant_id'] ] ?? array( 'first_name' => 'Pat', 'last_name' => 'Doe' );
					$out[] = $row + array( 'first_name' => $p['first_name'], 'last_name' => $p['last_name'] );
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_invites`' ) && 1 === preg_match( "/family_id = '([^']+)'/", $query, $m ) ) {
			return array_values( array_filter( $this->invites, static fn( array $r ): bool => $r['family_id'] === $m[1] ) );
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_deletion_requests`' ) ) {
			return array_values( $this->deletion_requests );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		if ( str_contains( $query, 'FROM `wp_clm_mobile_devices`' ) && 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
			return array_key_exists( $m[1], $this->devices ) ? array( 'revoked_at' => $this->devices[ $m[1] ] ) : null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_families`' ) && 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
			return $this->families[ $m[1] ] ?? null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_records`' ) ) {
			if ( 1 === preg_match( "/family_id = '([^']+)'/", $query, $m ) ) {
				foreach ( $this->records as $row ) {
					if ( $row['family_id'] === $m[1] ) {
						return $row;
					}
				}
				return null;
			}
			if ( 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
				return $this->records[ $m[1] ] ?? null;
			}
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_invites`' ) && 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
			return $this->invites[ $m[1] ] ?? null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_deletion_requests`' ) && 1 === preg_match( "/id = '([^']+)'/", $query, $m ) ) {
			return $this->deletion_requests[ $m[1] ] ?? null;
		}
		return null;
	}

	public function query( string $query ): int|false {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audit_rows[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_families' ) ) {
			$this->families[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_family_members' ) ) {
			$this->family_members[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_records' ) ) {
			$this->records[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_invites' ) ) {
			$this->invites[ (string) $data['id'] ] = $data;
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		unset( $format, $where_format );
		$id = (string) ( $where['id'] ?? '' );
		if ( str_ends_with( $table, 'clm_emergency_families' ) && isset( $this->families[ $id ] ) ) {
			$this->families[ $id ] = $data + $this->families[ $id ];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_records' ) && isset( $this->records[ $id ] ) ) {
			$this->records[ $id ] = $data + $this->records[ $id ];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_invites' ) && isset( $this->invites[ $id ] ) ) {
			$this->invites[ $id ] = $data + $this->invites[ $id ];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_deletion_requests' ) && isset( $this->deletion_requests[ $id ] ) ) {
			$this->deletion_requests[ $id ] = $data + $this->deletion_requests[ $id ];
			return 1;
		}
		return 0;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $where_format = null ): int|false {
		unset( $where_format );
		if ( str_ends_with( $table, 'clm_emergency_family_members' ) && isset( $where['family_id'] ) ) {
			$before = count( $this->family_members );
			$this->family_members = array_filter(
				$this->family_members,
				static fn( array $r ): bool => $r['family_id'] !== $where['family_id']
			);
			return $before - count( $this->family_members );
		}
		if ( str_ends_with( $table, 'clm_emergency_records' ) ) {
			if ( isset( $where['id'] ) && isset( $this->records[ (string) $where['id'] ] ) ) {
				unset( $this->records[ (string) $where['id'] ] );
				return 1;
			}
			if ( isset( $where['family_id'] ) ) {
				$before = count( $this->records );
				$this->records = array_filter(
					$this->records,
					static fn( array $r ): bool => $r['family_id'] !== $where['family_id']
				);
				return $before - count( $this->records );
			}
			return 0;
		}
		if ( str_ends_with( $table, 'clm_emergency_invites' ) && isset( $where['family_id'] ) ) {
			$this->invites = array_filter( $this->invites, static fn( array $r ): bool => $r['family_id'] !== $where['family_id'] );
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_deletion_requests' ) && isset( $where['family_id'] ) ) {
			$this->deletion_requests = array_filter( $this->deletion_requests, static fn( array $r ): bool => $r['family_id'] !== $where['family_id'] );
			return 1;
		}
		if ( str_ends_with( $table, 'clm_emergency_families' ) && isset( $where['id'] ) && isset( $this->families[ (string) $where['id'] ] ) ) {
			unset( $this->families[ (string) $where['id'] ] );
			return 1;
		}
		return 0;
	}
}

final class MobileEmergencyManagementTest extends TestCase {
	private const SECRETARY_ID  = 9101;
	private const VIEW_ONLY_ID  = 9102;

	private mixed $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MobileEmergencyWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb                     = $GLOBALS['wpdb'];
		$this->originalUsers                    = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_now']                = '2027-01-11 09:00:00';
		$GLOBALS['clm_test_uuid_counter']       = 1;
		$GLOBALS['clm_test_session_token']      = '';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;

		$this->db = new MobileEmergencyWpdb();
		$this->db->groups = array(
			1 => array( 'id' => 1, 'label' => 'Group 1', 'active' => 1, 'display_order' => 1 ),
			2 => array( 'id' => 2, 'label' => 'Group 2', 'active' => 1, 'display_order' => 2 ),
		);
		$this->db->participants = array(
			'part-1' => array(
				'id'         => 'part-1',
				'group_id'   => 1,
				'first_name' => 'Ruth',
				'last_name'  => 'Moyo',
				'active'     => 1,
				'leave_date' => null,
			),
		);
		$this->db->user_groups = array(
			self::SECRETARY_ID => array( 1, 2 ),
			self::VIEW_ONLY_ID => array( 1 ),
		);
		$GLOBALS['wpdb'] = $this->db;

		$GLOBALS['clm_test_users'][ self::SECRETARY_ID ] = new WP_User(
			self::SECRETARY_ID,
			array( Capabilities::ROLE_SECRETARY ),
			array(
				Capabilities::ACCESS_CONSOLE   => true,
				Capabilities::VIEW_EMERGENCY   => true,
				Capabilities::MANAGE_EMERGENCY => true,
			)
		);
		$GLOBALS['clm_test_users'][ self::VIEW_ONLY_ID ] = new WP_User(
			self::VIEW_ONLY_ID,
			array( Capabilities::ROLE_GROUP_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_EMERGENCY => true,
			)
		);
	}

	protected function tearDown(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		$GLOBALS['wpdb']         = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_privacy_policy_url'] = '';
		unset( $GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] );
		$GLOBALS['clm_test_posts'] = array();
	}

	public function test_routes_expose_full_emergency_management_under_emergency_read(): void {
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
		foreach ( array(
			"'/emergency-participants'",
			"'/emergency-families',\n\t\t\t'POST'",
			"'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})',\n\t\t\t'GET'",
			"'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})',\n\t\t\t'PATCH'",
			"'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/delete'",
			"'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/record'",
			"'/emergency-records/(?P<id>[A-Za-z0-9_-]{1,64})'",
			"'/emergency-records/(?P<id>[A-Za-z0-9_-]{1,64})/delete'",
			"'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/invites'",
			"'/emergency-invites/(?P<id>[A-Za-z0-9_-]{1,64})/revoke'",
			"'/emergency-deletion-requests'",
			"'/emergency-deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})'",
			"'/emergency-deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})/resolve'",
		) as $snippet ) {
			self::assertStringContainsString( $snippet, $routes );
		}
		self::assertNotEmpty( Mobile_Routes::class );
	}

	public function test_secretary_can_manage_families_records_invites_and_deletion_requests_over_mobile(): void {
		$this->setDevice( 'device-sec', self::SECRETARY_ID, 'admin', 'schedule:read emergency:read' );
		$overview = Mobile::emergency_families();
		self::assertTrue( $overview['canManageEmergency'] );

		$created = Mobile::create_emergency_family(
			array(
				'groupId' => 1,
				'name'    => 'Moyo Household',
				'notes'   => 'Corner house',
				'members' => array(
					array(
						'participantId'      => 'part-1',
						'relationship'       => 'Mother',
						'isPrimaryContact'   => true,
						'canReportForFamily' => true,
					),
				),
			)
		);
		$familyId = $created['id'];
		self::assertSame( 'Moyo Household', $created['name'] );
		self::assertSame( 'Corner house', $created['notes'] );
		self::assertCount( 1, $created['members'] );

		$updated = Mobile::update_emergency_family(
			$familyId,
			array(
				'groupId' => 1,
				'name'    => 'Moyo Family',
				'notes'   => 'Blue gate',
			)
		);
		self::assertSame( 'Moyo Family', $updated['name'] );

		$savedRecord = Mobile::upsert_emergency_record(
			$familyId,
			array(
				'payload' => array(
					'contactName'                  => 'Ruth Moyo',
					'contactPhone'                 => '+27 82 000 0000',
					'contactEmail'                 => 'ruth@example.test',
					'currentAddress'               => array(
						'line1'   => '12 Acacia Rd',
						'city'    => 'Dalton',
						'country' => 'South Africa',
					),
					'emergencyContactName'         => 'Thabo Moyo',
					'emergencyContactRelationship' => 'Brother',
					'emergencyContactPhone'        => '+27 82 111 1111',
					'emergencyContactEmail'        => '',
					'emergencyAddress'             => array(
						'line1'   => '14 Acacia Rd',
						'city'    => 'Dalton',
						'country' => 'South Africa',
					),
					'additionalNotes'              => 'Gate code 1234',
				),
			)
		);
		$revealed = Mobile::reveal_emergency_record( (string) $savedRecord['id'] );
		self::assertSame( 'Ruth Moyo', $revealed['payload']['contactName'] );
		self::assertSame( 'Gate code 1234', $revealed['payload']['additionalNotes'] );

		$reqId = 'del-req-1';
		$this->db->deletion_requests[ $reqId ] = array(
			'id'                => $reqId,
			'family_id'         => $familyId,
			'group_id'          => 1,
			'status'            => 'open',
			'encrypted_payload' => Security::encrypt_json(
				array( 'requesterName' => 'Ruth Moyo', 'reason' => 'Moving congregation' ),
				'emergency_deletion_request',
				$reqId,
				1
			),
			'requested_at'      => '2027-01-11 08:00:00',
			'created_at'        => '2027-01-11 08:00:00',
			'resolved_at'       => null,
			'resolved_by'       => null,
		);
		$reqs = Mobile::emergency_deletion_requests();
		self::assertCount( 1, $reqs['requests'] );
		$reqDetail = Mobile::reveal_emergency_deletion_request( $reqId );
		self::assertSame( 'Moving congregation', $reqDetail['payload']['reason'] );

		$resolved = Mobile::resolve_emergency_deletion_request( $reqId, array( 'deleteRecord' => true ) );
		self::assertTrue( $resolved['success'] );
		self::assertTrue( $resolved['recordDeleted'] );
		self::assertEmpty( $this->db->records );

		$deleted = Mobile::delete_emergency_family( $familyId );
		self::assertTrue( $deleted['success'] );
		self::assertEmpty( $this->db->families );
	}

	public function test_view_only_device_cannot_manage_emergency_and_browser_session_stays_required_outside_mobile(): void {
		$this->setDevice( 'device-view', self::VIEW_ONLY_ID, 'admin', 'schedule:read emergency:read' );
		$overview = Mobile::emergency_families();
		self::assertFalse( $overview['canManageEmergency'] );

		$this->expectDomainError( 'forbidden', static fn(): array => Mobile::create_emergency_family( array( 'groupId' => 1, 'name' => 'Blocked' ) ) );
		$this->expectDomainError( 'forbidden', static fn(): array => Mobile::emergency_deletion_requests() );

		// Direct domain calls outside Mobile::as_emergency_manager() still enforce require_browser_session().
		$this->setDevice( 'device-sec', self::SECRETARY_ID, 'admin', 'schedule:read emergency:read' );
		$this->db->families['fam-direct'] = array(
			'id'         => 'fam-direct',
			'group_id'   => 1,
			'name'       => 'Direct Family',
			'notes'      => null,
			'created_at' => '2027-01-11 08:00:00',
			'updated_at' => '2027-01-11 08:00:00',
		);
		$caught = false;
		try {
			Emergency::get_family( 'fam-direct' );
		} catch ( Sensitive_Domain_Error ) {
			$caught = true;
		}
		self::assertTrue( $caught, 'Emergency::get_family must still require a browser session outside as_mobile_device().' );
	}

	/**
	 * The shared contract fixture must describe what the server really returns
	 * and accepts, so the Android app and the web app can build against it.
	 */
	public function test_contract_fixture_matches_the_answers_the_server_returns(): void {
		$fixture = $this->fixture();
		$this->allowInvites( '2030-01-09 09:00:00' );
		$this->addFixtureParticipants( $fixture );
		$this->setDevice( 'device-sec', self::SECRETARY_ID, 'admin', 'schedule:read emergency:read' );

		$participants = Mobile::emergency_participants();
		self::assertSame( self::shape( $fixture['participants'] ), self::shape( $participants ) );

		// Ticking "can send reports for this family" where it reaches another
		// member is a field-service decision, as in WordPress.
		$this->expectDomainError( 'group_forbidden', static fn(): array => Mobile::create_emergency_family( $fixture['familyWriteRequest'] ) );
		$this->db->families = array();
		$this->grantFieldService();

		// The fixture's request bodies are accepted as they are.
		$created  = Mobile::create_emergency_family( $fixture['familyWriteRequest'] );
		$familyId = (string) $created['id'];
		// This family has no record yet, so the save says that none was seen.
		$saved    = Mobile::upsert_emergency_record( $familyId, array( 'expectedUpdatedAt' => null ) + $fixture['recordWriteRequest'] );
		self::assertSame( self::shape( $fixture['recordWritten'] ), self::shape( $saved ) );

		$revealed = Mobile::reveal_emergency_record( (string) $saved['id'] );
		self::assertSame( self::shape( $fixture['revealedRecord'] ), self::shape( $revealed ) );
		self::assertSame( $fixture['revealedRecord']['source'], $revealed['source'] );
		self::assertNull( $revealed['consentVersion'] );
		self::assertNull( $revealed['consentHash'] );
		self::assertNull( $revealed['consentedAt'] );
		// Everything but the receipt time is the fixture's example, value for value.
		$expected = $fixture['revealedRecord']['payload'];
		$actual   = $revealed['payload'];
		unset( $expected['receivedAt'], $actual['receivedAt'] );
		self::assertSame( self::sorted( $expected ), self::sorted( $actual ) );
		self::assertIsFloat( $revealed['payload']['currentAddress']['latitude'] );
		self::assertNull( $revealed['payload']['emergencyAddress']['latitude'] );
		self::assertNull( $revealed['payload']['emergencyAddress']['longitude'] );

		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2}\z/', $fixture['inviteCreateRequest']['expiresAt'] );
		$invite = Mobile::issue_emergency_invite( $familyId, $fixture['inviteCreateRequest'] );
		self::assertSame( self::shape( $fixture['inviteCreated'] ), self::shape( $invite ) );
		self::assertSame( $fixture['inviteCreateRequest']['expiresAt'], $invite['expiresAt'] );
		self::assertSame( $fixture['inviteCreated']['expiresAt'], $invite['expiresAt'] );
		self::assertStringEndsWith( '#t=' . $invite['token'], $invite['link'] );
		self::assertStringEndsWith( '#t=' . $fixture['inviteCreated']['token'], $fixture['inviteCreated']['link'] );

		// Family detail, now with two members, a record summary and an invite.
		$detail = Mobile::emergency_family( $familyId );
		self::assertCount( 2, $detail['members'] );
		self::assertSame( self::shape( $fixture['familyDetail'] ), self::shape( $detail ) );
		self::assertSame( $fixture['inviteCreateRequest']['expiresAt'] . ' 23:59:59', $detail['invites'][0]['expiresAt'] );
		self::assertCount( 2, $fixture['familyDetail']['invites'] );
		self::assertFalse( $fixture['familyDetail']['invites'][0]['disabled'] );
		self::assertTrue( $fixture['familyDetail']['invites'][1]['disabled'] );
		foreach ( $fixture['familyDetail']['invites'] as $example ) {
			self::assertSame( self::shape( $detail['invites'][0] ), self::shape( $example ) );
		}

		$overview = Mobile::emergency_families();
		self::assertTrue( $fixture['families']['canManageEmergency'] );
		self::assertSame( self::shape( $fixture['families'] ), self::shape( $overview ) );
		self::assertSame( $fixture['families']['groups'], $overview['groups'] );

		// One open request for the family and one resolved request with no family.
		$this->addDeletionRequest( 'del-open', $familyId, 1, 'open', $fixture['deletionRequestDetail']['payload'] );
		$this->addDeletionRequest( 'del-done', null, 2, 'resolved', $fixture['deletionRequestDetail']['payload'] );
		$list = Mobile::emergency_deletion_requests();
		self::assertSame( array( 'requests' ), array_keys( $list ) );
		self::assertCount( 2, $list['requests'] );
		self::assertCount( 2, $fixture['deletionRequests']['requests'] );
		foreach ( array( 0, 1 ) as $index ) {
			self::assertSame( self::shape( $fixture['deletionRequests']['requests'][ $index ] ), self::shape( $list['requests'][ $index ] ) );
			self::assertSame( $fixture['deletionRequests']['requests'][ $index ]['status'], $list['requests'][ $index ]['status'] );
		}
		self::assertNull( $fixture['deletionRequests']['requests'][1]['familyId'] );
		self::assertNull( $list['requests'][1]['familyId'] );
		self::assertIsInt( $fixture['deletionRequests']['requests'][1]['resolvedBy'] );
		self::assertIsInt( $list['requests'][1]['resolvedBy'] );

		$requestDetail = Mobile::reveal_emergency_deletion_request( 'del-open' );
		self::assertSame( self::shape( $fixture['deletionRequestDetail'] ), self::shape( $requestDetail ) );

		$resolved = Mobile::resolve_emergency_deletion_request( 'del-open', $fixture['deletionRequestResolveRequest'] );
		self::assertSame( $fixture['deletionRequestResolved'], $resolved );
	}

	public function test_contract_fixture_request_keys_and_limits_are_the_servers(): void {
		$fixture = $this->fixture();
		$limits  = $fixture['limits'];
		$this->allowInvites( '2030-01-09 09:00:00' );
		$this->addFixtureParticipants( $fixture );
		$this->setDevice( 'device-sec', self::SECRETARY_ID, 'admin', 'schedule:read emergency:read' );
		$this->grantFieldService();

		// The bodies carry exactly the keys the routes let through.
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
		self::assertSame( array( 'groupId', 'name', 'notes', 'members' ), array_keys( $fixture['familyWriteRequest'] ) );
		self::assertStringContainsString( "array( 'groupId', 'name', 'notes', 'members' )", $routes );
		self::assertStringContainsString( "array( 'groupId', 'name', 'notes', 'members', 'expectedUpdatedAt' )", $routes );
		self::assertSame( array( 'payload', 'expectedUpdatedAt' ), array_keys( $fixture['recordWriteRequest'] ) );
		self::assertSame( $fixture['revealedRecord']['updatedAt'], $fixture['recordWriteRequest']['expectedUpdatedAt'] );
		self::assertStringContainsString( "array( 'payload', 'expectedUpdatedAt' )", $routes );
		self::assertSame( array( 'label', 'expiresAt', 'maxUses' ), array_keys( $fixture['inviteCreateRequest'] ) );
		self::assertStringContainsString( "array( 'label', 'expiresAt', 'maxUses' )", $routes );
		self::assertSame( array( 'deleteRecord' ), array_keys( $fixture['deletionRequestResolveRequest'] ) );
		self::assertStringContainsString( "array( 'deleteRecord' )", $routes );

		// Member keys are the ones Emergency::replace_members accepts, and no others.
		foreach ( $fixture['familyWriteRequest']['members'] as $member ) {
			self::assertSame( array( 'participantId', 'relationship', 'isPrimaryContact', 'canReportForFamily' ), array_keys( $member ) );
		}
		$extraKey                           = $fixture['familyWriteRequest'];
		$extraKey['members'][0]['nickname'] = 'Lex';
		$this->expectRefused( static fn(): array => Mobile::create_emergency_family( $extraKey ) );

		// The record payload keys are the ones Emergency::overseer_payload accepts, and no others.
		$extraField                        = $fixture['recordWriteRequest'];
		$extraField['payload']['nickname'] = 'Lex';
		$extraAddress                      = $fixture['recordWriteRequest'];
		$extraAddress['payload']['currentAddress']['what3words'] = 'one.two.three';

		// Text at each limit is accepted; one character more is refused.
		$atLimit                               = $fixture['familyWriteRequest'];
		$atLimit['name']                       = str_repeat( 'n', $limits['familyNameMax'] );
		$atLimit['notes']                      = str_repeat( 'o', $limits['familyNotesMax'] );
		$atLimit['members'][0]['relationship'] = str_repeat( 'r', $limits['relationshipMax'] );
		$family                                = Mobile::create_emergency_family( $atLimit );
		$familyId                              = (string) $family['id'];
		self::assertSame( $atLimit['name'], $family['name'] );
		self::assertSame( $atLimit['notes'], $family['notes'] );

		$this->expectRefused( static fn(): array => Mobile::upsert_emergency_record( $familyId, $extraField ) );
		$this->expectRefused( static fn(): array => Mobile::upsert_emergency_record( $familyId, $extraAddress ) );

		$tooLong = array(
			'name'  => str_repeat( 'n', $limits['familyNameMax'] + 1 ),
			'notes' => str_repeat( 'o', $limits['familyNotesMax'] + 1 ),
		);
		foreach ( $tooLong as $field => $value ) {
			$body           = $fixture['familyWriteRequest'];
			$body[ $field ] = $value;
			$this->expectRefused( static fn(): array => Mobile::create_emergency_family( $body ) );
		}
		$longRelationship                               = $fixture['familyWriteRequest'];
		$longRelationship['members'][0]['relationship'] = str_repeat( 'r', $limits['relationshipMax'] + 1 );
		$this->expectRefused( static fn(): array => Mobile::create_emergency_family( $longRelationship ) );

		// Invites: label length, number of uses, and how far ahead the last day may be.
		$today   = new DateTimeImmutable( '2030-01-09' );
		$lastDay = $today->modify( '+' . $limits['inviteMaxDays'] . ' days' )->format( 'Y-m-d' );
		$widest  = array(
			'label'     => str_repeat( 'l', $limits['inviteLabelMax'] ),
			'expiresAt' => $lastDay,
			'maxUses'   => $limits['inviteMaxUses'],
		);
		$invite  = Mobile::issue_emergency_invite( $familyId, $widest );
		self::assertSame( $lastDay, $invite['expiresAt'] );
		self::assertSame( $limits['inviteMaxUses'], $invite['maxUses'] );
		$sameDay = Mobile::issue_emergency_invite( $familyId, array( 'expiresAt' => $today->format( 'Y-m-d' ) ) + $widest );
		self::assertSame( '2030-01-09', $sameDay['expiresAt'] );

		$this->expectRefused( static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'label' => str_repeat( 'l', $limits['inviteLabelMax'] + 1 ) ) + $widest ) );
		$this->expectRefused( static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'maxUses' => $limits['inviteMaxUses'] + 1 ) + $widest ) );
		$this->expectDomainError(
			'invalid_expiry',
			static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'expiresAt' => $today->modify( '+' . ( $limits['inviteMaxDays'] + 1 ) . ' days' )->format( 'Y-m-d' ) ) + $widest )
		);
		$this->expectDomainError(
			'invalid_expiry',
			static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'expiresAt' => '2030-01-08' ) + $widest )
		);
		// A full date-time is not a date: the apps must send YYYY-MM-DD only.
		$this->expectRefused( static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'expiresAt' => '2030-01-23 23:59:59' ) + $widest ) );
		$this->expectRefused( static fn(): array => Mobile::issue_emergency_invite( $familyId, array( 'expiresAt' => '2030-01-23T23:59:59Z' ) + $widest ) );
	}

	/**
	 * Read the shared contract fixture.
	 *
	 * @return array<string,mixed>
	 */
	private function fixture(): array {
		return json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-emergency-management-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	/** Publish a Privacy Policy and fix today's date, as issuing an invite needs. */
	private function allowInvites( string $now ): void {
		$GLOBALS['clm_test_now']                = $now;
		$GLOBALS['clm_test_ssl']                = true;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731]         = new WP_Post( 731 );
	}

	/** Let the secretary account also manage field service, as the real role does. */
	private function grantFieldService(): void {
		$user = $GLOBALS['clm_test_users'][ self::SECRETARY_ID ];
		$user->caps[ Capabilities::MANAGE_FIELD_SERVICE ]    = true;
		$user->allcaps[ Capabilities::MANAGE_FIELD_SERVICE ] = true;
	}

	/**
	 * Put the fixture's example publishers into the fake database.
	 *
	 * @param array<string,mixed> $fixture Contract fixture.
	 */
	private function addFixtureParticipants( array $fixture ): void {
		$this->db->participants = array();
		foreach ( $fixture['participants']['participants'] as $person ) {
			$this->db->participants[ $person['id'] ] = array(
				'id'         => $person['id'],
				'group_id'   => $person['groupId'],
				'first_name' => $person['firstName'],
				'last_name'  => $person['lastName'],
				'active'     => $person['active'] ? 1 : 0,
				'leave_date' => null,
			);
		}
	}

	/**
	 * Store one encrypted deletion request, as the public form does.
	 *
	 * @param array<string,mixed> $payload Request contents.
	 */
	private function addDeletionRequest( string $id, ?string $familyId, int $groupId, string $status, array $payload ): void {
		$resolved                           = 'resolved' === $status;
		$this->db->deletion_requests[ $id ] = array(
			'id'                => $id,
			'family_id'         => $familyId,
			'group_id'          => $groupId,
			'status'            => $status,
			'encrypted_payload' => Security::encrypt_json( $payload, 'emergency_deletion_request', $id, $groupId ),
			'requested_at'      => '2030-01-09 07:45:00',
			'created_at'        => '2030-01-09 07:45:00',
			'resolved_at'       => $resolved ? '2030-01-09 08:30:00' : null,
			'resolved_by'       => $resolved ? (string) self::SECRETARY_ID : null,
		);
	}

	/**
	 * Reduce a value to its key names, so two answers can be compared by shape.
	 * A list is described by its first item; an empty list or a plain value by null.
	 */
	private static function shape( mixed $value ): mixed {
		if ( ! is_array( $value ) || array() === $value ) {
			return null;
		}
		if ( array_is_list( $value ) ) {
			return array( self::shape( $value[0] ) );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$out[ $key ] = self::shape( $item );
		}
		ksort( $out );
		return $out;
	}

	/** Sort keys at every level so key order does not matter in a comparison. */
	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array_map( array( self::class, 'sorted' ), $value );
		if ( ! array_is_list( $out ) ) {
			ksort( $out );
		}
		return $out;
	}

	private function expectRefused( callable $fn ): void {
		try {
			$fn();
		} catch ( Domain_Error $error ) {
			self::assertGreaterThanOrEqual( 400, $error->status() );
			return;
		}
		self::fail( 'Expected the server to refuse this request.' );
	}

	private function setDevice( string $id, int $userId, string $mode, string $scopes ): void {
		$GLOBALS['clm_test_current_user_id'] = $userId;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		$this->db->devices[ $id ] = null;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'         => $id,
				'wp_user_id' => $userId,
				'mode'       => $mode,
				'scopes'     => $scopes,
			)
		);
	}

	private function expectDomainError( string $code, callable $fn ): void {
		try {
			$fn();
			self::fail( 'Expected Domain_Error ' . $code );
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code() );
		}
	}
}

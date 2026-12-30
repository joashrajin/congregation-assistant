<?php
/**
 * Congregation-wide field-service group roster PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;

defined( 'ABSPATH' ) || exit;

/** Build bounded, printable group rosters without persisting files. */
final class Group_Roster_Export {
	/** Maximum active groups accepted by one export. */
	public const MAX_GROUPS = 25;

	/** Maximum participant rows inspected by one export. */
	public const MAX_PARTICIPANTS = 2000;

	/** Keep each landscape sheet readable at ordinary A4 print size. */
	private const GROUPS_PER_SHEET = 5;

	/** Maximum displayed members in one group. */
	private const MAX_MEMBERS_PER_GROUP = 100;

	/**
	 * Build the active-only notice-board roster PDF.
	 *
	 * @param string $effective_date       Validated effective date in Y-m-d form.
	 * @param array  $authorized_group_ids Exact active group collection authorized for this request.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When roster data or PDF rendering is unavailable.
	 */
	public static function build( string $effective_date, array $authorized_group_ids ): array {
		return self::render_snapshot( self::snapshot( $effective_date, $authorized_group_ids ) );
	}

	/**
	 * Build the elders' roster PDF, including inactive current members.
	 *
	 * @param string $effective_date       Validated effective date in Y-m-d form.
	 * @param array  $authorized_group_ids Exact active group collection authorized for this request.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When roster data or PDF rendering is unavailable.
	 */
	public static function build_for_elders( string $effective_date, array $authorized_group_ids ): array {
		return self::render_snapshot( self::snapshot_for_elders( $effective_date, $authorized_group_ids ) );
	}

	/**
	 * Build an elders-only working PDF from one exact saved builder snapshot.
	 *
	 * Unlike the live roster variants, the participant placement and leadership
	 * projection is supplied by Group_Builder. No plan is written or changed here.
	 *
	 * @param string              $effective_date Planned roster date in Y-m-d form.
	 * @param array<string,mixed> $plan          Reconciled saved builder snapshot.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When the snapshot or PDF rendering is invalid.
	 */
	public static function build_for_builder_draft( string $effective_date, array $plan ): array {
		return self::render_snapshot( self::snapshot_for_builder_draft( $effective_date, $plan ) );
	}

	/**
	 * Read an immutable in-memory snapshot for the active-only notice-board roster.
	 *
	 * @param string $effective_date       Validated effective date in Y-m-d form.
	 * @param array  $authorized_group_ids Exact active group collection authorized for this request.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int}
	 * @throws \RuntimeException When roster data is unavailable.
	 */
	public static function snapshot( string $effective_date, array $authorized_group_ids ): array {
		return self::snapshot_variant( $effective_date, $authorized_group_ids, false );
	}

	/**
	 * Read an immutable in-memory snapshot for the elders' roster, including inactive current members.
	 *
	 * @param string $effective_date       Validated effective date in Y-m-d form.
	 * @param array  $authorized_group_ids Exact active group collection authorized for this request.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int}
	 * @throws \RuntimeException When roster data is unavailable.
	 */
	public static function snapshot_for_elders( string $effective_date, array $authorized_group_ids ): array {
		return self::snapshot_variant( $effective_date, $authorized_group_ids, true );
	}

	/**
	 * Build an immutable in-memory snapshot from one exact saved builder plan.
	 *
	 * @param string              $effective_date Planned roster date in Y-m-d form.
	 * @param array<string,mixed> $plan           Reconciled saved builder snapshot.
	 * @return array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int}
	 * @throws \RuntimeException When the saved builder snapshot is invalid.
	 */
	public static function snapshot_for_builder_draft( string $effective_date, array $plan ): array {
		$date    = self::effective_date( $effective_date );
		$version = filter_var(
			$plan['version'] ?? null,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 4294967295,
				),
			)
		);
		if ( false === $version ) {
			throw new \RuntimeException( 'The saved group-builder draft version is invalid.' );
		}
		$version           = (int) $version;
		$roster            = self::builder_roster( $plan );
		$congregation_name = self::congregation_name();
		$count             = array_sum(
			array_map(
				static fn( array $group ): int => count( $group['members'] ),
				$roster
			)
		);

		return array(
			'congregation_name' => $congregation_name,
			'date'              => $date,
			'roster'            => $roster,
			'elders_copy'       => false,
			'builder_draft'     => true,
			'builder_version'   => $version,
			'count'             => $count,
		);
	}

	/**
	 * Render a previously captured roster snapshot to PDF bytes without database reads.
	 *
	 * @param array<string,mixed> $snapshot Immutable roster snapshot from snapshot*().
	 * @phpstan-param array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int} $snapshot
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When PDF rendering is unavailable.
	 */
	public static function render_snapshot( array $snapshot ): array {
		$bytes    = self::pdf(
			$snapshot['congregation_name'],
			$snapshot['date'],
			$snapshot['roster'],
			$snapshot['elders_copy'],
			$snapshot['builder_draft'],
			$snapshot['builder_version']
		);
		$filename = $snapshot['builder_draft']
			? 'clm-field-service-groups-draft-v' . (string) $snapshot['builder_version'] . '-' . $snapshot['date']->format( 'Y-m-d' ) . '.pdf'
			: 'clm-field-service-groups-' . ( $snapshot['elders_copy'] ? 'elders-' : '' ) . $snapshot['date']->format( 'Y-m-d' ) . '.pdf';

		return array(
			'mime'     => 'application/pdf',
			'filename' => $filename,
			'bytes'    => $bytes,
			'count'    => $snapshot['count'],
		);
	}

	/**
	 * Read and shape one explicitly labelled live roster snapshot.
	 *
	 * @param string $effective_date       Validated effective date in Y-m-d form.
	 * @param array  $authorized_group_ids Exact active group collection authorized for this request.
	 * @param bool   $include_inactive     Whether inactive current members are included.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int}
	 * @throws \RuntimeException When roster data is unavailable.
	 */
	private static function snapshot_variant( string $effective_date, array $authorized_group_ids, bool $include_inactive ): array {
		$date              = self::effective_date( $effective_date );
		$groups            = self::groups( $authorized_group_ids );
		$participants      = self::participants( $groups );
		$roster            = self::roster( $groups, $participants, $date, $include_inactive );
		$congregation_name = self::congregation_name();
		$count             = array_sum(
			array_map(
				static fn( array $group ): int => count( $group['members'] ),
				$roster
			)
		);

		return array(
			'congregation_name' => $congregation_name,
			'date'              => $date,
			'roster'            => $roster,
			'elders_copy'       => $include_inactive,
			'builder_draft'     => false,
			'builder_version'   => 0,
			'count'             => $count,
		);
	}

	/**
	 * Read the complete active group collection in its configured display order.
	 *
	 * @param array $authorized_group_ids Exact active group collection authorized for this request.
	 * @phpstan-param list<int> $authorized_group_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the authorized collection or stored groups are invalid.
	 */
	private static function groups( array $authorized_group_ids ): array {
		global $wpdb;

		$expected = array_values( array_unique( array_map( 'absint', $authorized_group_ids ) ) );
		sort( $expected, SORT_NUMERIC );
		if ( array() === $expected || count( $expected ) !== count( $authorized_group_ids ) || in_array( 0, $expected, true ) || count( $expected ) > self::MAX_GROUPS ) {
			throw new \RuntimeException( 'The authorized group roster scope is invalid.' );
		}

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,label,primary_participant_id,assistant_participant_id
				 FROM %i
				 WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL
				 ORDER BY display_order,id
				 LIMIT %d',
				Installer::table( 'groups' ),
				self::MAX_GROUPS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The active group roster could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_GROUPS ) {
			throw new \RuntimeException( 'The active group roster exceeds the supported group limit.' );
		}
		if ( array() === $rows ) {
			throw new \RuntimeException( 'No active groups are available for this roster.' );
		}

		$seen = array();
		foreach ( $rows as $row ) {
			$group_id = filter_var(
				$row['id'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 65535,
					),
				)
			);
			if ( false === $group_id || isset( $seen[ (int) $group_id ] ) ) {
				throw new \RuntimeException( 'The active group roster contains an invalid group.' );
			}
			$seen[ (int) $group_id ] = true;
		}
		$actual = array_map( 'intval', array_keys( $seen ) );
		sort( $actual, SORT_NUMERIC );
		if ( $actual !== $expected ) {
			throw new \RuntimeException( 'The active group collection changed. Prepare the roster again.' );
		}
		return array_values( $rows );
	}

	/**
	 * Read the bounded public participant projection needed by the roster.
	 *
	 * Inactive rows remain in this projection so a stale group-role reference can
	 * fail closed and the separately labelled elders' copy can include inactive
	 * people who still belong to the congregation on its effective date.
	 *
	 * @param list<array<string,mixed>> $groups Active group rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the bounded participant projection cannot be read safely.
	 */
	private static function participants( array $groups ): array {
		global $wpdb;

		$group_ids    = array_map( static fn( array $group ): int => (int) $group['id'], $groups );
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$arguments    = array_merge(
			array( Installer::table( 'participants' ) ),
			$group_ids,
			array( self::MAX_PARTICIPANTS + 1 )
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated value is a generated list of %d placeholders and the variadic arguments contain its values.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,group_id,first_name,last_name,active,is_elder,is_ministerial_servant,is_baptized,join_date,leave_date
				 FROM %i
				 WHERE group_id IN ($placeholders)
				 ORDER BY group_id,last_name,first_name,id
				 LIMIT %d",
				...$arguments
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The group participant roster could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'The group participant roster exceeds the supported participant limit.' );
		}
		return array_values( $rows );
	}

	/**
	 * Shape database rows into the presentation-only roster model.
	 *
	 * @param list<array<string,mixed>> $groups       Active group rows.
	 * @param list<array<string,mixed>> $participants Participant projection.
	 * @param \DateTimeImmutable        $date         Effective calendar date.
	 * @param bool                      $include_inactive Whether inactive current members are included.
	 * @return list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>
	 * @throws \RuntimeException When a row is malformed or a group exceeds its member limit.
	 */
	private static function roster( array $groups, array $participants, \DateTimeImmutable $date, bool $include_inactive = false ): array {
		$authorized_groups = array_fill_keys(
			array_map( static fn( array $group ): int => (int) $group['id'], $groups ),
			true
		);
		$by_id             = array();
		$members           = array_fill_keys( array_keys( $authorized_groups ), array() );
		foreach ( $participants as $participant ) {
			$id       = trim( (string) ( $participant['id'] ?? '' ) );
			$group_id = (int) ( $participant['group_id'] ?? 0 );
			if ( '' === $id || ! isset( $authorized_groups[ $group_id ] ) || isset( $by_id[ $id ] ) ) {
				throw new \RuntimeException( 'The group participant roster contains an invalid participant.' );
			}
			$by_id[ $id ] = $participant;
			if ( ! self::membership_covers( $participant, $date ) || ( ! $include_inactive && 1 !== (int) ( $participant['active'] ?? 0 ) ) ) {
				continue;
			}
			$members[ $group_id ][] = self::member_label( $participant, $include_inactive );
			if ( count( $members[ $group_id ] ) > self::MAX_MEMBERS_PER_GROUP ) {
				throw new \RuntimeException( 'A group exceeds the supported roster member limit.' );
			}
		}

		$out = array();
		foreach ( $groups as $group ) {
			$group_id = (int) $group['id'];
			$out[]    = array(
				'id'        => $group_id,
				'label'     => self::upper( self::clean_text( $group['label'] ?? '' ) ),
				'overseer'  => self::role_name( $group['primary_participant_id'] ?? null, $group_id, $by_id, $date, 'overseer' ),
				'assistant' => self::role_name( $group['assistant_participant_id'] ?? null, $group_id, $by_id, $date, 'assistant' ),
				'members'   => $members[ $group_id ],
			);
		}
		return $out;
	}

	/**
	 * Shape a saved builder projection into the common printable roster model.
	 *
	 * Retirement-planned groups are omitted. Every remaining builder participant,
	 * including an inactive current member, is printed under the proposed group.
	 * Incomplete placement is made conspicuous in a dedicated review column.
	 *
	 * @param array<string,mixed> $plan Reconciled saved builder snapshot.
	 * @return list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>
	 * @throws \RuntimeException When the snapshot is malformed or unsafe to render.
	 */
	private static function builder_roster( array $plan ): array {
		if ( true !== ( $plan['hasDraft'] ?? false ) || true === ( $plan['hasConflicts'] ?? false ) ) {
			throw new \RuntimeException( 'The saved group-builder draft is unavailable or conflicted.' );
		}
		$groups       = $plan['groups'] ?? null;
		$participants = $plan['participants'] ?? null;
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || array() === $groups || count( $groups ) > self::MAX_GROUPS ) {
			throw new \RuntimeException( 'The saved group-builder group collection is invalid.' );
		}
		if ( ! is_array( $participants ) || ! array_is_list( $participants ) || count( $participants ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'The saved group-builder participant collection is invalid.' );
		}

		$retained      = array();
		$retired       = array();
		$seen_groups   = array();
		$leadership    = array();
		$member_groups = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) ) {
				throw new \RuntimeException( 'The saved group-builder group collection is invalid.' );
			}
			$group_id = filter_var(
				$group['id'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 65535,
					),
				)
			);
			if ( false === $group_id || isset( $seen_groups[ (int) $group_id ] ) ) {
				throw new \RuntimeException( 'The saved group-builder group collection is invalid.' );
			}
			$group_id                 = (int) $group_id;
			$seen_groups[ $group_id ] = true;
			$leadership[ $group_id ]  = $group;
			if ( true === ( $group['retirementPlanned'] ?? false ) ) {
				$retired[ $group_id ] = true;
				continue;
			}
			$label = self::upper( self::clean_text( $group['label'] ?? '' ) );
			if ( '' === $label ) {
				throw new \RuntimeException( 'The saved group-builder group label is invalid.' );
			}
			$retained[ $group_id ]      = $label;
			$member_groups[ $group_id ] = array();
		}
		if ( array() === $retained ) {
			throw new \RuntimeException( 'The saved group-builder draft must retain an active group.' );
		}

		$people     = array();
		$unassigned = array();
		foreach ( $participants as $participant ) {
			if ( ! is_array( $participant ) ) {
				throw new \RuntimeException( 'The saved group-builder participant collection is invalid.' );
			}
			$id = trim( (string) ( $participant['id'] ?? '' ) );
			if ( '' === $id || isset( $people[ $id ] ) ) {
				throw new \RuntimeException( 'The saved group-builder participant collection is invalid.' );
			}
			$target = $participant['proposedGroupId'] ?? null;
			if ( null !== $target ) {
				$target = filter_var(
					$target,
					FILTER_VALIDATE_INT,
					array(
						'options' => array(
							'min_range' => 1,
							'max_range' => 65535,
						),
					)
				);
				if ( false === $target || isset( $retired[ (int) $target ] ) || ! isset( $retained[ (int) $target ] ) ) {
					throw new \RuntimeException( 'The saved group-builder draft contains an invalid proposed placement.' );
				}
				$target = (int) $target;
			}
			$person = array(
				'id'                     => $id,
				'group_id'               => $target,
				'first_name'             => (string) ( $participant['firstName'] ?? '' ),
				'last_name'              => (string) ( $participant['lastName'] ?? '' ),
				'active'                 => true === ( $participant['active'] ?? false ) ? 1 : 0,
				'is_elder'               => true === ( $participant['isElder'] ?? false ) ? 1 : 0,
				'is_ministerial_servant' => true === ( $participant['isMinisterialServant'] ?? false ) ? 1 : 0,
				'is_baptized'            => true === ( $participant['isBaptized'] ?? false ) ? 1 : 0,
			);
			if ( '' === trim( self::person_name( $person ) ) ) {
				throw new \RuntimeException( 'The saved group-builder participant name is invalid.' );
			}
			$people[ $id ] = $person;
			$label         = self::member_label( $person, true );
			if ( null === $target ) {
				$unassigned[] = $label;
				continue;
			}
			$member_groups[ $target ][] = $label;
			if ( count( $member_groups[ $target ] ) > self::MAX_MEMBERS_PER_GROUP ) {
				throw new \RuntimeException( 'A proposed group exceeds the supported roster member limit.' );
			}
		}
		if ( count( $unassigned ) > self::MAX_MEMBERS_PER_GROUP ) {
			throw new \RuntimeException( 'The unassigned builder roster exceeds the supported member limit.' );
		}

		$out = array();
		foreach ( $retained as $group_id => $label ) {
			$entry        = $leadership[ $group_id ];
			$overseer_id  = self::builder_role_id( $entry['proposedOverseerParticipantId'] ?? null );
			$assistant_id = self::builder_role_id( $entry['proposedAssistantParticipantId'] ?? null );
			$duplicate    = null !== $overseer_id && $overseer_id === $assistant_id;
			$out[]        = array(
				'id'        => $group_id,
				'label'     => $label,
				'overseer'  => $duplicate ? 'REVIEW REQUIRED' : self::builder_role_name( $overseer_id, $group_id, $people ),
				'assistant' => $duplicate ? 'REVIEW REQUIRED' : self::builder_role_name( $assistant_id, $group_id, $people ),
				'members'   => $member_groups[ $group_id ],
			);
		}
		if ( array() !== $unassigned ) {
			$out[] = array(
				'id'        => 0,
				'label'     => 'UNASSIGNED - REVIEW REQUIRED',
				'overseer'  => 'NOT APPLICABLE',
				'assistant' => 'NOT APPLICABLE',
				'members'   => $unassigned,
			);
		}
		return $out;
	}

	/**
	 * Return one canonical nullable builder leadership identifier.
	 *
	 * @param mixed $value Identifier candidate.
	 * @return string|null Canonical identifier or null.
	 * @throws \RuntimeException When a non-null identifier is empty.
	 */
	private static function builder_role_id( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$id = trim( (string) $value );
		if ( '' === $id ) {
			throw new \RuntimeException( 'The saved group-builder leadership is invalid.' );
		}
		return $id;
	}

	/**
	 * Resolve one proposed role without presenting an invalid choice as live-ready.
	 *
	 * Both builder leadership roles accept an active elder or ministerial servant
	 * who is proposed to remain in the same retained group.
	 *
	 * @param string|null                       $participant_id Proposed leader.
	 * @param int                               $group_id       Proposed group.
	 * @param array<string,array<string,mixed>> $people         Builder people by ID.
	 */
	private static function builder_role_name( ?string $participant_id, int $group_id, array $people ): string {
		if ( null === $participant_id ) {
			return 'NOT ASSIGNED - REVIEW REQUIRED';
		}
		$participant = $people[ $participant_id ] ?? null;
		if (
			! is_array( $participant )
			|| ( $participant['group_id'] ?? null ) !== $group_id
			|| 1 !== (int) ( $participant['active'] ?? 0 )
			|| ( 1 !== (int) ( $participant['is_elder'] ?? 0 ) && 1 !== (int) ( $participant['is_ministerial_servant'] ?? 0 ) )
		) {
			return 'REVIEW REQUIRED';
		}
		return self::person_name( $participant );
	}

	/**
	 * Whether a participant belongs on the roster at the selected date.
	 *
	 * @param array<string,mixed> $participant Participant row.
	 * @param \DateTimeImmutable  $date        Effective date.
	 * @return bool Whether the participant is a current member.
	 * @throws \RuntimeException When a stored membership date is malformed.
	 */
	private static function is_member_on( array $participant, \DateTimeImmutable $date ): bool {
		if ( 1 !== (int) ( $participant['active'] ?? 0 ) ) {
			return false;
		}
		return self::membership_covers( $participant, $date );
	}

	/**
	 * Whether the inclusive congregation-membership window covers a date.
	 *
	 * @param array<string,mixed> $participant Participant row.
	 * @param \DateTimeImmutable  $date        Effective date.
	 * @return bool Whether the participant belongs to the congregation on the date.
	 * @throws \RuntimeException When a stored membership date is malformed.
	 */
	private static function membership_covers( array $participant, \DateTimeImmutable $date ): bool {
		$effective = $date->format( 'Y-m-d' );
		$join      = self::optional_stored_date( $participant['join_date'] ?? null );
		$leave     = self::optional_stored_date( $participant['leave_date'] ?? null );
		return ( null === $join || $join <= $effective ) && ( null === $leave || $leave >= $effective );
	}

	/**
	 * Return a stored nullable date, rejecting malformed non-empty data.
	 *
	 * @param mixed $value Stored date candidate.
	 * @return string|null Canonical date or null.
	 * @throws \RuntimeException When a non-empty date is malformed.
	 */
	private static function optional_stored_date( mixed $value ): ?string {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		$date = self::effective_date( (string) $value );
		return $date->format( 'Y-m-d' );
	}

	/**
	 * Resolve a configured group role only when it remains eligible and current.
	 *
	 * @param mixed                             $id       Participant identifier.
	 * @param int                               $group_id Owning group identifier.
	 * @param array<string,array<string,mixed>> $by_id Participant rows keyed by ID.
	 * @param \DateTimeImmutable                $date     Effective date.
	 * @param string                            $role     Overseer or assistant role.
	 * @return string Eligible surname-first name, or an empty string.
	 * @throws \RuntimeException When stored membership dates are malformed.
	 */
	private static function role_name( mixed $id, int $group_id, array $by_id, \DateTimeImmutable $date, string $role ): string {
		$id = null === $id ? '' : trim( (string) $id );
		if ( '' === $id || ! isset( $by_id[ $id ] ) ) {
			return '';
		}
		$participant = $by_id[ $id ];
		if ( (int) ( $participant['group_id'] ?? 0 ) !== $group_id || ! self::is_member_on( $participant, $date ) ) {
			return '';
		}
		$eligible = in_array( $role, array( 'overseer', 'assistant' ), true )
			&& ( 1 === (int) ( $participant['is_elder'] ?? 0 ) || 1 === (int) ( $participant['is_ministerial_servant'] ?? 0 ) );
		if ( ! $eligible ) {
			return '';
		}
		return self::person_name( $participant );
	}

	/**
	 * Format one uppercase surname-first member row with role and status markers.
	 *
	 * @param array<string,mixed> $participant      Participant row.
	 * @param bool                $mark_inactive    Whether inactive rows need an explicit marker.
	 * @return string Display label.
	 */
	private static function member_label( array $participant, bool $mark_inactive = false ): string {
		$marker = '';
		if ( 1 === (int) ( $participant['is_elder'] ?? 0 ) ) {
			$marker = ' (ELDER)';
		} elseif ( 1 === (int) ( $participant['is_ministerial_servant'] ?? 0 ) ) {
			$marker = ' (MS)';
		} elseif (
			array_key_exists( 'is_baptized', $participant )
			&& in_array( $participant['is_baptized'], array( 0, '0', false ), true )
		) {
			$marker = ' (UBP)';
		}
		if ( $mark_inactive && 1 !== (int) ( $participant['active'] ?? 0 ) ) {
			$marker .= ' (INACTIVE)';
		}
		return self::person_name( $participant ) . $marker;
	}

	/**
	 * Format one uppercase surname-first participant name.
	 *
	 * @param array<string,mixed> $participant Participant row.
	 * @return string Display name.
	 */
	private static function person_name( array $participant ): string {
		$name = self::clean_text( $participant['last_name'] ?? '' ) . ' ' . self::clean_text( $participant['first_name'] ?? '' );
		return self::upper( trim( $name ) );
	}

	/**
	 * Return the configured congregation heading with a safe site-name fallback.
	 *
	 * @return string Uppercase congregation heading.
	 * @throws \RuntimeException When the congregation profile cannot be read safely.
	 */
	private static function congregation_name(): string {
		$profile = Congregation_Profile::values();
		$name    = self::clean_text( $profile['congregationName'] ?? '' );
		if ( '' === $name ) {
			$name = self::clean_text( get_bloginfo( 'name' ) );
		}
		if ( '' === $name ) {
			return 'CONGREGATION';
		}
		if ( 1 !== preg_match( '/\bcongregation\b/ui', $name ) ) {
			$name .= ' Congregation';
		}
		return self::upper( $name );
	}

	/**
	 * Parse an exact bounded calendar date.
	 *
	 * @param string $value Date candidate.
	 * @return \DateTimeImmutable Parsed date.
	 * @throws \RuntimeException When the date is invalid.
	 */
	private static function effective_date( string $value ): \DateTimeImmutable {
		if ( 1 !== preg_match( '/\A(20\d{2}|21\d{2}|2200)-(0[1-9]|1[0-2])-([0-2]\d|3[01])\z/D', $value ) ) {
			throw new \RuntimeException( 'The group roster effective date is invalid.' );
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			throw new \RuntimeException( 'The group roster effective date is invalid.' );
		}
		return $date;
	}

	/**
	 * Render a landscape A4 PDF with no script or remote-resource capability.
	 *
	 * @param string                                                                                 $congregation_name Congregation heading.
	 * @param \DateTimeImmutable                                                                     $date              Effective date.
	 * @param list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}> $groups            Shaped groups.
	 * @param bool                                                                                   $elders_copy       Whether this is the inactive-inclusive elders' copy.
	 * @param bool                                                                                   $builder_draft     Whether this is a non-live builder draft.
	 * @param int                                                                                    $builder_version   Saved builder version for draft labelling.
	 * @return string PDF bytes.
	 */
	private static function pdf( string $congregation_name, \DateTimeImmutable $date, array $groups, bool $elders_copy = false, bool $builder_draft = false, int $builder_version = 0 ): string {
		return Form_Pdf::render(
			self::pdf_html( $congregation_name, $date, $groups, $elders_copy, $builder_draft, $builder_version ),
			'landscape',
			'DejaVu Sans',
			'Group roster PDF generation failed.'
		);
	}

	/**
	 * Build escaped, self-contained PDF source.
	 *
	 * @param string                                                                                 $congregation_name Congregation heading.
	 * @param \DateTimeImmutable                                                                     $date              Effective date.
	 * @param list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}> $groups            Shaped groups.
	 * @param bool                                                                                   $elders_copy       Whether this is the inactive-inclusive elders' copy.
	 * @param bool                                                                                   $builder_draft     Whether this is a non-live builder draft.
	 * @param int                                                                                    $builder_version   Saved builder version for draft labelling.
	 * @return string Escaped PDF HTML.
	 */
	private static function pdf_html( string $congregation_name, \DateTimeImmutable $date, array $groups, bool $elders_copy = false, bool $builder_draft = false, int $builder_version = 0 ): string {
		$sheets = '';
		$chunks = array_chunk( $groups, self::GROUPS_PER_SHEET );
		foreach ( $chunks as $chunk_index => $chunk ) {
			$group_width = number_format( 97 / count( $chunk ), 4, '.', '' );
			$columns     = '<colgroup><col style="width:3%">'
				. str_repeat( '<col style="width:' . $group_width . '%">', count( $chunk ) )
				. '</colgroup>';
			$sizer       = '<tr class="column-sizer" aria-hidden="true"><th style="width:3%"></th>'
				. str_repeat( '<th style="width:' . $group_width . '%"></th>', count( $chunk ) )
				. '</tr>';
			$copy_label  = $builder_draft
				? "ELDERS' WORKING DRAFT VERSION " . (string) $builder_version . ' - PROPOSED PLACEMENTS - NOT LIVE'
				: "ELDERS' COPY - INCLUDES INACTIVE PARTICIPANTS";
			$copy_head   = $elders_copy || $builder_draft
				? '<tr class="copy-label"><th colspan="' . (string) ( count( $chunk ) + 1 ) . '">' . self::html( $copy_label ) . '</th></tr>'
				: '';
			$head        = '<tr><th class="number" rowspan="3">No.</th>';
			foreach ( $chunk as $group ) {
				$head .= '<th class="group-name">' . self::html( $group['label'] ) . '</th>';
			}
			$head .= '</tr><tr>';
			foreach ( $chunk as $group ) {
				$head .= '<th class="role">OVERSEER: ' . self::html( $group['overseer'] ) . '</th>';
			}
			$head .= '</tr><tr>';
			foreach ( $chunk as $group ) {
				$head .= '<th class="role">ASSISTANT: ' . self::html( $group['assistant'] ) . '</th>';
			}
			$head .= '</tr>';

			$row_count = max( 1, ...array_map( static fn( array $group ): int => count( $group['members'] ), $chunk ) );
			$body      = '';
			for ( $row_index = 0; $row_index < $row_count; ++$row_index ) {
				$body .= '<tr><td class="number">' . (string) ( $row_index + 1 ) . '</td>';
				foreach ( $chunk as $group ) {
					$body .= '<td>' . self::html( $group['members'][ $row_index ] ?? '' ) . '</td>';
				}
				$body .= '</tr>';
			}

			$sheets .= '<section class="sheet' . ( array_key_last( $chunks ) === $chunk_index ? ' last' : '' ) . '">'
				. '<header><h1>' . self::html( self::upper( $congregation_name ) ) . '</h1>'
				. '<h2>FIELD SERVICE GROUPS: ' . self::html( self::upper( $date->format( 'F Y' ) ) ) . '</h2>'
				. '<h3>' . self::html( $builder_draft ? 'GROUP BUILDER DRAFT VERSION ' . (string) $builder_version . ' - NOT LIVE' : ( $elders_copy ? "ELDERS' COPY" : 'NOTICE BOARD' ) ) . '</h3></header>'
				. '<table>' . $columns . '<thead>' . $sizer . $copy_head . $head . '</thead><tbody>' . $body . '</tbody></table>'
				. '<footer><div>' . self::html( $builder_draft ? 'Confidential: Elders Only - proposed placements; includes inactive non-departed participants' : ( $elders_copy ? 'Confidential: Elders Only - includes inactive current members' : 'Confidential: Elders Only' ) ) . '</div><div>' . self::html( $builder_draft ? 'Planned effective: ' : 'Effective: ' ) . self::html( $date->format( 'j F Y' ) ) . '</div></footer>'
				. '</section>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{size:A4 landscape;margin:8mm 15mm}html{padding:0;color:#111;font-family:"DejaVu Sans",sans-serif;font-size:8pt}body{margin:0;padding:0}'
			. '.sheet{page-break-after:always}.sheet.last{page-break-after:auto}header{text-align:center;margin:0 0 4pt}h1,h2,h3{margin:0;font-weight:700;line-height:1.18}h1{font-size:13pt}h2{font-size:11pt;margin-top:2pt}h3{font-size:10pt;margin-top:2pt}'
			. 'table{border-collapse:collapse;table-layout:fixed;width:100%}thead{display:table-header-group}tr{page-break-inside:avoid}th,td{box-sizing:border-box;border:.75pt solid #111;padding:2.2pt 2pt;vertical-align:middle;overflow-wrap:break-word}tr.column-sizer{height:0;font-size:0;line-height:0}tr.column-sizer th{height:0;padding:0;border:0;background:transparent}'
			. 'th{background:#e5e5e5;font-weight:700;text-align:left;line-height:1.1}tr.copy-label th{text-align:center;background:#333;color:#fff;font-size:8pt;letter-spacing:.15pt}th.group-name{text-align:center;font-size:9pt}th.role{font-size:7.4pt;height:13pt}.number{width:3%;max-width:3%;text-align:right;font-weight:700}td{height:13pt;line-height:1.08}'
			. 'footer{margin-top:4pt;font-size:8pt;line-height:1.45;page-break-inside:avoid}'
			. '</style></head><body>' . $sheets . '</body></html>';
	}

	/**
	 * Normalize stored text without carrying control whitespace into PDF layout.
	 *
	 * @param mixed $value Stored value.
	 * @return string Clean text.
	 */
	private static function clean_text( mixed $value ): string {
		$text = trim( (string) $value );
		$text = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
		$text = is_string( $text ) ? preg_replace( '/\s+/u', ' ', $text ) : null;
		return is_string( $text ) ? trim( $text ) : '';
	}

	/**
	 * Uppercase Unicode display text.
	 *
	 * @param string $value Clean text.
	 * @return string Uppercase text.
	 */
	private static function upper( string $value ): string {
		return mb_strtoupper( $value, 'UTF-8' );
	}

	/**
	 * Escape one already-clean value for the self-contained PDF HTML.
	 *
	 * @param string $value Clean text.
	 * @return string Escaped HTML.
	 */
	private static function html( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}
}

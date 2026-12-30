<?php
/**
 * Service Overseer group visits: scheduled group visits, future rotation generator, and Overview projection.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service Overseer group visits, managed by exact Coordinators and Service
 * Overseers holding every active group.
 *
 * Each visit names one active group, a start and end date (1 to MAX_SPAN_DAYS
 * days, defaulting to a Saturday-Sunday weekend in the UI and generator), a
 * status, and optional notes encrypted bound to the visit id with no group (so
 * combining groups never needs a rewrap). Notes are returned only in the
 * managing bundle and never appear in the printable notice-board PDF or on
 * anyone's Overview.
 *
 * Publishers see their own group's upcoming planned or postponed visits on
 * their Overview; Group Overseers also see a pre-visit reminder; Secretaries
 * see all upcoming visits with a service-records reminder; Service Overseers
 * see all upcoming visits. Every write increases row_version, and changes or
 * removals require the version read (409 stale_row otherwise). Contract:
 * contracts/fixtures/mobile-group-visits-v1.json.
 */
final class Group_Visits {
	public const STATUS_PLANNED   = 'planned';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_POSTPONED = 'postponed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUSES         = array( self::STATUS_PLANNED, self::STATUS_COMPLETED, self::STATUS_POSTPONED, self::STATUS_CANCELLED );

	/** Statuses shown on Overview and in the printable notice-board PDF. */
	public const OVERVIEW_STATUSES = array( self::STATUS_PLANNED, self::STATUS_POSTPONED );

	public const INTERVAL_MONTHLY       = 'monthly';
	public const INTERVAL_EVERY_2_WEEKS = 'every_2_weeks';
	public const INTERVAL_EVERY_3_WEEKS = 'every_3_weeks';
	public const INTERVAL_EVERY_4_WEEKS = 'every_4_weeks';
	public const INTERVALS              = array(
		self::INTERVAL_MONTHLY,
		self::INTERVAL_EVERY_2_WEEKS,
		self::INTERVAL_EVERY_3_WEEKS,
		self::INTERVAL_EVERY_4_WEEKS,
	);

	public const REMINDER_GROUP_OVERSEER = 'group_overseer';
	public const REMINDER_SECRETARY      = 'secretary';
	public const REMINDER_ROLES          = array( self::REMINDER_GROUP_OVERSEER, self::REMINDER_SECRETARY );

	public const MAX_RANGE_DAYS      = 1100;
	public const DEFAULT_PAST_DAYS   = 365;
	public const DEFAULT_FUTURE_DAYS = 550;
	public const MAX_SPAN_DAYS       = 7;
	public const MAX_VISITS          = 400;
	public const MAX_GENERATE_COUNT  = 24;
	public const NOTES_MAX           = 4000;
	public const OVERVIEW_DAYS       = 180;
	public const OVERVIEW_MAX_VISITS = 12;

	/** Keys a saved visit may carry. */
	public const SAVE_KEYS = array( 'id', 'rowVersion', 'groupId', 'startDate', 'endDate', 'status', 'notes' );

	/** Keys a future-schedule generation request may carry. */
	public const GENERATE_KEYS = array( 'startDate', 'interval', 'count', 'groupIds', 'skipCongregationEvents', 'save' );

	private const NOTES_PURPOSE    = 'group_visit.notes';
	private const MAX_ROW_VERSION  = 4294967295;
	private const BLOCKING_EVENTS  = array( 'assembly', 'convention', 'circuit-visit' );
	private const MAX_EVENT_SHIFTS = 4;

	/**
	 * Whether the current WordPress user is an exact Coordinator or Service
	 * Overseer holding every active group, read fresh.
	 */
	public static function can_manage_current_user(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User || null === Capabilities::exact_group_visit_role( $user ) ) {
			return false;
		}
		return true === Access::refresh_current_user_permission( Capabilities::MANAGE_SERVICE_SCHEDULE )
			&& Security::can_all_active_groups( Capabilities::MANAGE_SERVICE_SCHEDULE );
	}

	/**
	 * REST permission callback for browser group-visit routes.
	 */
	public static function browser_permission(): bool|\WP_Error {
		if ( self::can_manage_current_user() ) {
			return true;
		}
		return new \WP_Error(
			'clm_group_visits_forbidden',
			__( 'Only the Coordinator or Service Overseer can manage group visits.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The group visits from $from to $to with their decrypted notes, plus all
	 * active groups in display order.
	 *
	 * @param mixed $from_input First date (Y-m-d), DEFAULT_PAST_DAYS before today when absent.
	 * @param mixed $to_input   Last date (Y-m-d), DEFAULT_FUTURE_DAYS after today when absent.
	 * @return array<string,mixed> The bundle in the contract shape.
	 * @throws Domain_Error When the range is invalid or holds too many visits.
	 */
	public static function bundle( mixed $from_input = null, mixed $to_input = null ): array {
		return Access::with_provisioning_lock(
			static function () use ( $from_input, $to_input ): array {
				self::require_manager();
				// The rows are every group's visits, an inactive group's too, so
				// none is left counting toward MAX_VISITS where nobody can change it.
				$today         = Input::today();
				[ $from, $to ] = self::range( $from_input, $to_input, $today );
				$groups        = self::active_groups();
				$rows          = self::visit_rows_between( $from, $to, false );
				return array(
					'today'  => $today,
					'from'   => $from,
					'to'     => $to,
					'groups' => array_map(
						static fn( array $group ): array => array(
							'id'   => $group['id'],
							'name' => $group['label'],
						),
						$groups
					),
					'visits' => array_map(
						static fn( array $row ): array => self::shape_visit( $row ),
						$rows
					),
				);
			}
		);
	}

	/**
	 * Planned and postponed group visits in a date range, without notes, for
	 * the printable notice-board PDF.
	 *
	 * @param mixed $from_input First date (Y-m-d), today when absent.
	 * @param mixed $to_input   Last date (Y-m-d), DEFAULT_FUTURE_DAYS after today when absent.
	 * @return array{from:string,to:string,visits:list<array{id:string,groupId:int,groupName:string,startDate:string,endDate:string,status:string}>}
	 */
	public static function for_export( mixed $from_input = null, mixed $to_input = null ): array {
		return Access::with_provisioning_lock(
			static function () use ( $from_input, $to_input ): array {
				self::require_manager();
				$today        = Input::today();
				$default_from = $today;
				$default_to   = self::add_days( $today, self::DEFAULT_FUTURE_DAYS );
				$from         = null === $from_input || '' === $from_input ? $default_from : self::date( $from_input, 'from' );
				$to           = null === $to_input || '' === $to_input ? $default_to : self::date( $to_input, 'to' );
				if ( $to < $from ) {
					throw new Domain_Error( 'The last date must not be before the first.', 400, 'invalid_request' );
				}
				if ( $to > self::add_days( $from, self::MAX_RANGE_DAYS ) ) {
					throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
				}
				$rows   = self::visit_rows_between( $from, $to );
				$visits = array();
				foreach ( $rows as $row ) {
					if ( ! in_array( (string) $row['status'], self::OVERVIEW_STATUSES, true ) ) {
						continue;
					}
					$visits[] = array(
						'id'        => (string) $row['id'],
						'groupId'   => (int) $row['group_id'],
						'groupName' => self::group_label_from_row( $row ),
						'startDate' => (string) $row['start_date'],
						'endDate'   => (string) $row['end_date'],
						'status'    => (string) $row['status'],
					);
				}
				return array(
					'from'   => $from,
					'to'     => $to,
					'visits' => $visits,
				);
			}
		);
	}

	/**
	 * Add a group visit, or change one (id and rowVersion given). An absent key
	 * keeps the stored value; notes sent as null or '' clears them.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved visit.
	 */
	public static function save( array $input ): array {
		Input::assert_exact_keys( $input, self::SAVE_KEYS, 'group visit' );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				self::require_manager();
				$value = $input['id'] ?? null;
				$id    = null === $value || '' === $value ? null : Input::id( $value, 'id' );
				$id    = Db::transaction(
					static fn(): string => null === $id ? self::create( $input ) : self::update( $id, $input )
				);
				$row   = self::visit_row( $id, false );
				if ( null === $row ) {
					throw new \RuntimeException( 'The saved group visit could not be read back.' );
				}
				return self::shape_visit( $row );
			}
		);
	}

	/**
	 * Preview or save a future rotation of Service Overseer group visits.
	 *
	 * Starts at $input['startDate'] (if Saturday, each visit spans Sat-Sun;
	 * otherwise a single day) and steps across active groups by the requested
	 * interval, optionally skipping assembly, convention and circuit-visit
	 * weekends.
	 *
	 * @param array<string,mixed> $input Request body matching GENERATE_KEYS.
	 * @return array{saved:bool,visits:list<array<string,mixed>>,skippedEvents:list<array{date:string,label:string,type:string}>,alreadyPlanned:list<array<string,mixed>>}
	 */
	public static function generate( array $input ): array {
		Input::assert_exact_keys( $input, self::GENERATE_KEYS, 'group visit schedule' );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				self::require_manager();
				$start_date = self::date( $input['startDate'] ?? null, 'startDate' );
				$interval   = array_key_exists( 'interval', $input )
					? self::interval( $input['interval'] )
					: self::INTERVAL_MONTHLY;
				$skip       = array_key_exists( 'skipCongregationEvents', $input )
					? Input::boolean( $input['skipCongregationEvents'], 'skipCongregationEvents' )
					: true;
				$save       = array_key_exists( 'save', $input )
					? Input::boolean( $input['save'], 'save' )
					: false;
				$groups     = self::active_groups();
				if ( array() === $groups ) {
					throw new Domain_Error( 'There are no active groups to schedule visits for.', 409, 'no_groups' );
				}
				$ordered = self::ordered_groups_for_generate( $groups, $input['groupIds'] ?? null );
				$count   = array_key_exists( 'count', $input ) && null !== $input['count']
					? Input::integer( $input['count'], 1, self::MAX_GENERATE_COUNT, 'count' )
					: min( count( $ordered ), self::MAX_GENERATE_COUNT );

				$today             = Input::today();
				[ $w_from, $w_to ] = self::default_window( $today );
				$events            = $skip ? self::blocking_events_between( $start_date, $w_to ) : array();
				$existing          = self::open_visits_by_group_between( $start_date, $w_to );
				$start_obj         = new \DateTimeImmutable( $start_date, new \DateTimeZone( 'UTC' ) );
				$span_days         = 6 === (int) $start_obj->format( 'N' ) ? 1 : 0;
				$ordinal_weekday   = (int) floor( ( (int) $start_obj->format( 'j' ) - 1 ) / 7 ) + 1;
				$target_iso_day    = (int) $start_obj->format( 'N' );
				// Consecutive visits stay at least this far apart, so a visit
				// moved for an event pushes the later ones on instead of putting
				// two groups on back-to-back weekends. Twenty-eight days never
				// moves an undisturbed monthly date (same weekday each month).
				$min_gap = self::INTERVAL_MONTHLY === $interval ? 28 : self::interval_weeks( $interval ) * 7;

				$planned         = array();
				$skipped_events  = array();
				$skipped_seen    = array();
				$already_planned = array();
				$prev_start      = '';
				$prev_end        = '';

				for ( $i = 0; $i < $count; ++$i ) {
					$group     = $ordered[ $i % count( $ordered ) ];
					$candidate = self::step_candidate_date( $start_obj, $interval, $i, $target_iso_day, $ordinal_weekday );
					if ( '' !== $prev_start ) {
						$earliest = max( self::add_days( $prev_start, $min_gap ), self::add_days( $prev_end, 1 ) );
						if ( $candidate < $earliest ) {
							$candidate = self::weekday_on_or_after( $earliest, $target_iso_day );
						}
					}
					$cand_end = self::add_days( $candidate, $span_days );
					if ( $skip && array() !== $events ) {
						for ( $shift = 0; ; ++$shift ) {
							$clash = self::overlapping_event( $candidate, $cand_end, $events );
							if ( null === $clash ) {
								break;
							}
							if ( $shift >= self::MAX_EVENT_SHIFTS ) {
								throw new Domain_Error(
									sprintf(
										'No weekend near %s is free of assemblies, conventions and circuit visits. Choose another first date, or turn off skipping those weekends.',
										esc_html( $candidate )
									),
									409,
									'no_free_date'
								);
							}
							$skip_key = $candidate . '|' . $clash['id'];
							if ( ! isset( $skipped_seen[ $skip_key ] ) ) {
								$skipped_seen[ $skip_key ] = true;
								$skipped_events[]          = array(
									'date'  => $candidate,
									'label' => $clash['label'],
									'type'  => $clash['type'],
								);
							}
							$candidate = self::add_days( $candidate, 7 );
							$cand_end  = self::add_days( $candidate, $span_days );
						}
					}
					if ( $candidate < $w_from || $cand_end > $w_to ) {
						throw new Domain_Error( 'Generated visit dates must fall within a year ago to eighteen months from now.', 400, 'date_out_of_range' );
					}
					$prev_start = $candidate;
					$prev_end   = $cand_end;
					$item       = array(
						'groupId'   => $group['id'],
						'groupName' => $group['label'],
						'startDate' => $candidate,
						'endDate'   => $cand_end,
						'status'    => self::STATUS_PLANNED,
					);
					// The group already has a planned or postponed visit over these
					// dates (a rotation generated twice, say): leave it out, and say so.
					if ( self::overlaps_open_visit( (int) $group['id'], $candidate, $cand_end, $existing ) ) {
						$already_planned[] = $item;
						continue;
					}
					$planned[] = $item;
				}

				if ( ! $save ) {
					return array(
						'saved'          => false,
						'visits'         => $planned,
						'skippedEvents'  => $skipped_events,
						'alreadyPlanned' => $already_planned,
					);
				}

				$saved_visits = Db::transaction(
					static function () use ( $planned ): array {
						global $wpdb;
						self::assert_room( count( $planned ) );
						$now  = Input::now();
						$user = self::actor();
						$out  = array();
						foreach ( $planned as $item ) {
							self::assert_active_group( (int) $item['groupId'] );
							$id = Input::uuid();
							Db::assert_write(
								$wpdb->insert(
									Tables::name( 'service_overseer_group_visits' ),
									array(
										'id'              => $id,
										'group_id'        => (int) $item['groupId'],
										'start_date'      => (string) $item['startDate'],
										'end_date'        => (string) $item['endDate'],
										'status'          => self::STATUS_PLANNED,
										'notes_encrypted' => null,
										'row_version'     => 1,
										'created_by'      => $user,
										'updated_by'      => $user,
										'created_at'      => $now,
										'updated_at'      => $now,
									)
								),
								'The group visit schedule could not be saved.'
							);
							$out[] = array(
								'id'         => $id,
								'rowVersion' => 1,
								'groupId'    => (int) $item['groupId'],
								'groupName'  => (string) $item['groupName'],
								'startDate'  => (string) $item['startDate'],
								'endDate'    => (string) $item['endDate'],
								'status'     => self::STATUS_PLANNED,
								'notes'      => null,
							);
						}
						Security::require_audit(
							'group_visits.schedule_generate',
							'service_overseer_group_visit',
							'batch',
							null,
							'success',
							array( 'count' => count( $out ) )
						);
						return $out;
					}
				);

				return array(
					'saved'          => true,
					'visits'         => $saved_visits,
					'skippedEvents'  => $skipped_events,
					'alreadyPlanned' => $already_planned,
				);
			}
		);
	}

	/**
	 * Delete a group visit.
	 *
	 * @param string              $id    Visit id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 */
	public static function delete( string $id, array $input ): void {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'rowVersion' ), 'request' );
		$id = Input::id( $id, 'id' );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $input ): void {
				self::require_manager();
				Db::transaction(
					static function () use ( $wpdb, $id, $input ): void {
						$row = self::visit_row( $id, true );
						if ( null === $row ) {
							throw new Domain_Error( 'That group visit no longer exists.', 404, 'not_found' );
						}
						self::assert_row_version( $row, $input );
						Db::assert_write(
							$wpdb->delete( Tables::name( 'service_overseer_group_visits' ), array( 'id' => $id ), array( '%s' ) ),
							'The group visit could not be removed.'
						);
						Security::require_audit(
							'group_visits.visit_delete',
							'service_overseer_group_visit',
							$id,
							(int) $row['group_id']
						);
					}
				);
			}
		);
	}

	/**
	 * Upcoming planned or postponed group visits for a publisher's Overview:
	 * - Regular publishers see their own group's upcoming visits.
	 * - Group Overseers (by group primary/assistant participant or linked WP
	 *   Group Overseer role) also receive the 'group_overseer' reminder for
	 *   each group they oversee.
	 * - Secretaries (linked WP Secretary role) see all upcoming visits with
	 *   the 'secretary' reminder.
	 * - Service Overseers (linked WP Service Overseer role) see all upcoming
	 *   visits across all groups.
	 * Never includes private notes.
	 *
	 * @param string   $participant_id    The device's linked publisher.
	 * @param int      $group_id          The publisher's own group id.
	 * @param string   $today             The congregation's today (Y-m-d).
	 * @param int|null $device_wp_user_id Optional authenticated admin WP user id.
	 * @return list<array{id:string,groupId:int,groupName:string,startDate:string,endDate:string,status:string,forOwnGroup:bool,reminders:list<string>}>
	 * @throws \RuntimeException When visits cannot be read safely.
	 */
	public static function overview_for_participant(
		string $participant_id,
		int $group_id,
		string $today,
		?int $device_wp_user_id = null
	): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$today          = (string) Input::date( $today, 'today' );
		$horizon        = self::add_days( $today, self::OVERVIEW_DAYS );

		$audience            = self::participant_overview_audience( $participant_id, $device_wp_user_id );
		$overseen_group_ids  = $audience['overseenGroupIds'];
		$is_service_overseer = $audience['isServiceOverseer'];
		$is_secretary        = $audience['isSecretary'];
		$see_all_groups      = $is_service_overseer || $is_secretary;

		Db::clear_error();
		if ( $see_all_groups ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT v.id, v.group_id, v.start_date, v.end_date, v.status, g.label AS group_label
					 FROM %i v
					 INNER JOIN %i g ON g.id = v.group_id AND g.active = 1 AND g.deleted_at IS NULL
					 WHERE v.status IN ('planned','postponed') AND v.end_date >= %s AND v.start_date <= %s
					 ORDER BY v.start_date, v.id
					 LIMIT %d",
					Tables::name( 'service_overseer_group_visits' ),
					Tables::name( 'groups' ),
					$today,
					$horizon,
					self::OVERVIEW_MAX_VISITS
				),
				ARRAY_A
			);
		} else {
			$visible_groups = array_values(
				array_unique(
					array_filter(
						array_merge( array( $group_id ), $overseen_group_ids ),
						static fn( int $gid ): bool => $gid > 0
					)
				)
			);
			if ( array() === $visible_groups ) {
				return array();
			}
			$in   = implode( ',', array_fill( 0, count( $visible_groups ), '%d' ) );
			$args = array_merge(
				array(
					Tables::name( 'service_overseer_group_visits' ),
					Tables::name( 'groups' ),
				),
				$visible_groups,
				array( $today, $horizon, self::OVERVIEW_MAX_VISITS )
			);
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders and every value is a prepare argument.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT v.id, v.group_id, v.start_date, v.end_date, v.status, g.label AS group_label
					 FROM %i v
					 INNER JOIN %i g ON g.id = v.group_id AND g.active = 1 AND g.deleted_at IS NULL
					 WHERE v.group_id IN ({$in}) AND v.status IN ('planned','postponed') AND v.end_date >= %s AND v.start_date <= %s
					 ORDER BY v.start_date, v.id
					 LIMIT %d",
					...$args
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Group visits could not be read safely.' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$visit_group_id = (int) $row['group_id'];
			$reminders      = array();
			if ( in_array( $visit_group_id, $overseen_group_ids, true ) ) {
				$reminders[] = self::REMINDER_GROUP_OVERSEER;
			}
			if ( $is_secretary ) {
				$reminders[] = self::REMINDER_SECRETARY;
			}
			$out[] = array(
				'id'          => (string) $row['id'],
				'groupId'     => $visit_group_id,
				'groupName'   => self::group_label_from_row( $row ),
				'startDate'   => (string) $row['start_date'],
				'endDate'     => (string) $row['end_date'],
				'status'      => (string) $row['status'],
				'forOwnGroup' => $visit_group_id === $group_id,
				'reminders'   => $reminders,
			);
		}
		return $out;
	}

	/**
	 * Determine which roles/groups shape a participant's Overview group visits.
	 *
	 * @param string   $participant_id    Linked publisher id.
	 * @param int|null $device_wp_user_id Optional authenticated admin WP user id.
	 * @return array{overseenGroupIds:list<int>,isServiceOverseer:bool,isSecretary:bool}
	 */
	private static function participant_overview_audience( string $participant_id, ?int $device_wp_user_id ): array {
		global $wpdb;
		$overseen_group_ids  = array();
		$is_service_overseer = false;
		$is_secretary        = false;

		// 1. Groups where this participant is named primary or assistant overseer.
		Db::clear_error();
		$overseen_cols = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND (primary_participant_id = %s OR assistant_participant_id = %s) ORDER BY id LIMIT 100',
				Tables::name( 'groups' ),
				$participant_id,
				$participant_id
			)
		);
		if ( ! Db::has_error() && is_array( $overseen_cols ) ) {
			foreach ( $overseen_cols as $gid ) {
				$int_id = (int) $gid;
				if ( $int_id > 0 ) {
					$overseen_group_ids[] = $int_id;
				}
			}
		}

		// 2. WordPress user account(s) linked to this participant (plus admin device account).
		$wp_user_ids = array();
		if ( null !== $device_wp_user_id && $device_wp_user_id > 0 ) {
			$wp_user_ids[] = $device_wp_user_id;
		}
		Db::clear_error();
		$linked_user_cols = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT wp_user_id FROM %i WHERE participant_id = %s ORDER BY wp_user_id LIMIT 20',
				Tables::name( 'user_links' ),
				$participant_id
			)
		);
		if ( ! Db::has_error() && is_array( $linked_user_cols ) ) {
			foreach ( $linked_user_cols as $uid ) {
				$int_uid = (int) $uid;
				if ( $int_uid > 0 ) {
					$wp_user_ids[] = $int_uid;
				}
			}
		}
		$wp_user_ids = array_values( array_unique( $wp_user_ids ) );

		foreach ( $wp_user_ids as $uid ) {
			clean_user_cache( $uid );
			$user = get_user_by( 'id', $uid );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$role = Capabilities::exact_plugin_role( $user );
			if ( null === $role ) {
				continue;
			}
			if ( Capabilities::ROLE_SERVICE_OVERSEER === $role ) {
				$is_service_overseer = true;
			} elseif ( Capabilities::ROLE_SECRETARY === $role ) {
				$is_secretary = true;
			} elseif ( Capabilities::ROLE_GROUP_OVERSEER === $role ) {
				foreach ( Access::user_groups( $uid ) as $gid ) {
					if ( $gid > 0 ) {
						$overseen_group_ids[] = $gid;
					}
				}
			}
		}

		return array(
			'overseenGroupIds'  => array_values( array_unique( $overseen_group_ids ) ),
			'isServiceOverseer' => $is_service_overseer,
			'isSecretary'       => $is_secretary,
		);
	}

	/**
	 * Insert a new visit inside the caller's transaction.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return string The new visit id.
	 * @throws Domain_Error When input is invalid or stale.
	 */
	private static function create( array $input ): string {
		global $wpdb;
		if ( array_key_exists( 'rowVersion', $input ) && null !== $input['rowVersion'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
		$group_id   = Input::integer( $input['groupId'] ?? null, 1, PHP_INT_MAX, 'groupId' );
		$start_date = self::date( $input['startDate'] ?? null, 'startDate' );
		$end_date   = array_key_exists( 'endDate', $input ) && null !== $input['endDate'] && '' !== $input['endDate']
			? self::date( $input['endDate'], 'endDate' )
			: $start_date;
		$status     = array_key_exists( 'status', $input ) ? self::status( $input['status'] ) : self::STATUS_PLANNED;
		$notes      = self::notes( $input['notes'] ?? null );

		self::assert_date_span( $start_date, $end_date );
		self::assert_dates_in_window( $start_date, $end_date );
		self::assert_active_group( $group_id );
		self::assert_room( 1 );

		$id   = Input::uuid();
		$now  = Input::now();
		$user = self::actor();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'service_overseer_group_visits' ),
				array(
					'id'              => $id,
					'group_id'        => $group_id,
					'start_date'      => $start_date,
					'end_date'        => $end_date,
					'status'          => $status,
					'notes_encrypted' => self::encrypt_notes( $notes, $id ),
					'row_version'     => 1,
					'created_by'      => $user,
					'updated_by'      => $user,
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			),
			'The group visit could not be saved.'
		);
		Security::require_audit( 'group_visits.visit_create', 'service_overseer_group_visit', $id, $group_id );
		return $id;
	}

	/**
	 * Change a stored visit inside the caller's transaction.
	 *
	 * @param string              $id    Visit id.
	 * @param array<string,mixed> $input Request body.
	 * @return string The visit id.
	 * @throws Domain_Error When the visit is missing, stale, or invalid.
	 */
	private static function update( string $id, array $input ): string {
		global $wpdb;
		$row = self::visit_row( $id, true );
		if ( null === $row ) {
			throw new Domain_Error( 'That group visit no longer exists.', 404, 'not_found' );
		}
		self::assert_row_version( $row, $input );

		$group_id   = array_key_exists( 'groupId', $input ) ? Input::integer( $input['groupId'], 1, PHP_INT_MAX, 'groupId' ) : (int) $row['group_id'];
		$start_date = array_key_exists( 'startDate', $input ) ? self::date( $input['startDate'], 'startDate' ) : (string) $row['start_date'];
		$end_date   = array_key_exists( 'endDate', $input ) ? self::date( $input['endDate'], 'endDate' ) : (string) $row['end_date'];

		$dates_changed = $start_date !== (string) $row['start_date'] || $end_date !== (string) $row['end_date'];
		$group_changed = $group_id !== (int) $row['group_id'];

		self::assert_date_span( $start_date, $end_date );
		if ( $dates_changed ) {
			self::assert_dates_in_window( $start_date, $end_date );
		}
		if ( $group_changed ) {
			self::assert_active_group( $group_id );
		}
		if ( $dates_changed && ! self::in_default_window( (string) $row['start_date'], (string) $row['end_date'] ) ) {
			self::assert_room( 1 );
		}

		$data = array(
			'group_id'   => $group_id,
			'start_date' => $start_date,
			'end_date'   => $end_date,
		);
		if ( array_key_exists( 'status', $input ) ) {
			$data['status'] = self::status( $input['status'] );
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$data['notes_encrypted'] = self::encrypt_notes( self::notes( $input['notes'] ), $id );
		}
		$data['row_version'] = self::next_row_version( $row );
		$data['updated_by']  = self::actor();
		$data['updated_at']  = Input::now();

		Db::assert_write(
			$wpdb->update( Tables::name( 'service_overseer_group_visits' ), $data, array( 'id' => $id ) ),
			'The group visit could not be saved.'
		);
		Security::require_audit( 'group_visits.visit_update', 'service_overseer_group_visit', $id, $group_id );
		return $id;
	}

	/**
	 * Require an exact Coordinator or Service Overseer with all active groups.
	 *
	 * @throws Domain_Error When the caller may not manage group visits.
	 */
	private static function require_manager(): void {
		if ( ! self::can_manage_current_user() ) {
			throw new Domain_Error( 'Only the Coordinator or Service Overseer can manage group visits.', 403, 'group_visits_forbidden' );
		}
	}

	/**
	 * All active groups in display order.
	 *
	 * @return list<array{id:int,label:string}>
	 */
	private static function active_groups(): array {
		$group_ids = Security::current_user_groups();
		return array() === $group_ids ? array() : Groups::active_labels( $group_ids, true );
	}

	/**
	 * Require an active, non-deleted group (locked inside a transaction).
	 *
	 * @param int $group_id Group id.
	 * @throws \RuntimeException When the group cannot be checked safely.
	 * @throws Domain_Error When the group does not exist or is inactive.
	 */
	private static function assert_active_group( int $group_id ): void {
		global $wpdb;
		Db::clear_error();
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
				Tables::name( 'groups' ),
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The group could not be checked safely.' );
		}
		if ( null === $found ) {
			throw new Domain_Error( 'That group is no longer active.', 409, 'group_inactive' );
		}
	}

	/**
	 * Order active groups for the future-schedule generator.
	 *
	 * @param list<array{id:int,label:string}> $active_groups Active groups in display order.
	 * @param mixed                            $requested     Optional list of group ids.
	 * @return list<array{id:int,label:string}>
	 * @throws Domain_Error When groupIds is invalid or references an inactive group.
	 */
	private static function ordered_groups_for_generate( array $active_groups, mixed $requested ): array {
		if ( null === $requested || array() === $requested ) {
			return $active_groups;
		}
		if ( ! is_array( $requested ) || ! array_is_list( $requested ) ) {
			throw new Domain_Error( 'groupIds must be a list of group ids.', 400, 'invalid_request' );
		}
		$by_id = array();
		foreach ( $active_groups as $group ) {
			$by_id[ $group['id'] ] = $group;
		}
		$out  = array();
		$seen = array();
		foreach ( $requested as $raw_id ) {
			$gid = Input::integer( $raw_id, 1, PHP_INT_MAX, 'groupIds' );
			if ( ! isset( $by_id[ $gid ] ) ) {
				throw new Domain_Error( 'One of the chosen groups is no longer active.', 409, 'group_inactive' );
			}
			if ( isset( $seen[ $gid ] ) ) {
				continue;
			}
			$seen[ $gid ] = true;
			$out[]        = $by_id[ $gid ];
		}
		if ( array() === $out ) {
			throw new Domain_Error( 'Choose at least one active group.', 409, 'no_groups' );
		}
		return $out;
	}

	/**
	 * Compute the start date for step $index from $start_obj.
	 *
	 * @param \DateTimeImmutable $start_obj       Starting date.
	 * @param string             $interval        One of self::INTERVALS.
	 * @param int                $index           Zero-based step index.
	 * @param int                $target_iso_day  ISO weekday (1-7) of $start_obj.
	 * @param int                $ordinal_weekday Week-of-month ordinal (1-5) of $start_obj.
	 */
	private static function step_candidate_date(
		\DateTimeImmutable $start_obj,
		string $interval,
		int $index,
		int $target_iso_day,
		int $ordinal_weekday
	): string {
		if ( 0 === $index ) {
			return $start_obj->format( 'Y-m-d' );
		}
		if ( self::INTERVAL_MONTHLY === $interval ) {
			$total_months = ( (int) $start_obj->format( 'Y' ) * 12 ) + (int) $start_obj->format( 'n' ) - 1 + $index;
			$year         = intdiv( $total_months, 12 );
			$month        = ( $total_months % 12 ) + 1;
			$first        = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
			$first_day    = (int) $first->format( 'N' );
			$offset       = ( $target_iso_day - $first_day + 7 ) % 7;
			$day_of_mon   = 1 + $offset + ( ( $ordinal_weekday - 1 ) * 7 );
			$days_in      = (int) $first->format( 't' );
			while ( $day_of_mon > $days_in ) {
				$day_of_mon -= 7;
			}
			return sprintf( '%04d-%02d-%02d', $year, $month, $day_of_mon );
		}
		$weeks = self::interval_weeks( $interval );
		return $start_obj->modify( sprintf( '+%d days', $index * $weeks * 7 ) )->format( 'Y-m-d' );
	}

	/**
	 * Weeks between visits for a weekly interval (4 for monthly, which steps by month instead).
	 *
	 * @param string $interval One of self::INTERVALS.
	 */
	private static function interval_weeks( string $interval ): int {
		return match ( $interval ) {
			self::INTERVAL_EVERY_2_WEEKS => 2,
			self::INTERVAL_EVERY_3_WEEKS => 3,
			default => 4,
		};
	}

	/**
	 * The first date on or after $date that falls on ISO weekday $iso_day.
	 *
	 * @param string $date    Y-m-d.
	 * @param int    $iso_day ISO weekday (1 Monday to 7 Sunday).
	 */
	private static function weekday_on_or_after( string $date, int $iso_day ): string {
		$day = (int) ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'N' );
		return self::add_days( $date, ( $iso_day - $day + 7 ) % 7 );
	}

	/**
	 * Planned and postponed visits overlapping a range, by group id, for the
	 * generator to leave out visits a group already has.
	 *
	 * @param string $from First date.
	 * @param string $to   Last date.
	 * @return array<int,list<array{0:string,1:string}>> Group id => [start, end] pairs.
	 * @throws \RuntimeException When visits cannot be read safely.
	 */
	private static function open_visits_by_group_between( string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT group_id, start_date, end_date
				 FROM %i
				 WHERE status IN ('planned','postponed') AND end_date >= %s AND start_date <= %s
				 ORDER BY start_date, id
				 LIMIT %d",
				Tables::name( 'service_overseer_group_visits' ),
				$from,
				$to,
				self::MAX_VISITS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Group visits could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['group_id'] ][] = array( (string) $row['start_date'], (string) $row['end_date'] );
		}
		return $out;
	}

	/**
	 * Whether a group already has a planned or postponed visit over a span.
	 *
	 * @param int                                       $group_id Group id.
	 * @param string                                    $start    Span start.
	 * @param string                                    $end      Span end.
	 * @param array<int,list<array{0:string,1:string}>> $existing From open_visits_by_group_between().
	 */
	private static function overlaps_open_visit( int $group_id, string $start, string $end, array $existing ): bool {
		foreach ( $existing[ $group_id ] ?? array() as [ $visit_start, $visit_end ] ) {
			if ( $visit_start <= $end && $visit_end >= $start ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Assembly, convention and circuit-visit events in a range for rotation avoidance.
	 *
	 * @param string $from First date.
	 * @param string $to   Last date.
	 * @return list<array{id:string,type:string,label:string,start_date:string,end_date:string}>
	 * @throws \RuntimeException When events cannot be read safely.
	 */
	private static function blocking_events_between( string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, label, start_date, end_date
				 FROM %i
				 WHERE type IN ('assembly','convention','circuit-visit') AND end_date >= %s AND start_date <= %s
				 ORDER BY start_date, id
				 LIMIT 500",
				Tables::name( 'congregation_events' ),
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation events could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$type = (string) ( $row['type'] ?? '' );
			if ( ! in_array( $type, self::BLOCKING_EVENTS, true ) ) {
				continue;
			}
			$out[] = array(
				'id'         => (string) $row['id'],
				'type'       => $type,
				'label'      => trim( (string) ( $row['label'] ?? '' ) ),
				'start_date' => (string) $row['start_date'],
				'end_date'   => (string) $row['end_date'],
			);
		}
		return $out;
	}

	/**
	 * First congregation event overlapping a candidate visit span, or null.
	 *
	 * @param string                                                                            $start  Candidate start date.
	 * @param string                                                                            $end    Candidate end date.
	 * @param list<array{id:string,type:string,label:string,start_date:string,end_date:string}> $events Blocking events.
	 * @return array{id:string,type:string,label:string,start_date:string,end_date:string}|null
	 */
	private static function overlapping_event( string $start, string $end, array $events ): ?array {
		foreach ( $events as $event ) {
			if ( $event['start_date'] <= $end && $event['end_date'] >= $start ) {
				return $event;
			}
		}
		return null;
	}

	/**
	 * Require end_date >= start_date and span <= MAX_SPAN_DAYS.
	 *
	 * @param string $start_date Start date (Y-m-d).
	 * @param string $end_date   End date (Y-m-d).
	 * @throws Domain_Error When dates are reversed or span too many days.
	 */
	private static function assert_date_span( string $start_date, string $end_date ): void {
		if ( $end_date < $start_date ) {
			throw new Domain_Error( 'The end date must not be before the start date.', 400, 'invalid_date_range' );
		}
		$max_end = self::add_days( $start_date, self::MAX_SPAN_DAYS - 1 );
		if ( $end_date > $max_end ) {
			throw new Domain_Error( 'A group visit can span at most 7 days.', 400, 'span_too_long' );
		}
	}

	/**
	 * Require start and end dates inside the default window.
	 *
	 * @param string $start_date Start date (Y-m-d).
	 * @param string $end_date   End date (Y-m-d).
	 * @throws Domain_Error When outside the default window.
	 */
	private static function assert_dates_in_window( string $start_date, string $end_date ): void {
		[ $from, $to ] = self::default_window( Input::today() );
		if ( $start_date < $from || $end_date > $to ) {
			throw new Domain_Error( 'Choose visit dates from a year ago to eighteen months from now.', 400, 'date_out_of_range' );
		}
	}

	/**
	 * Whether a visit falls in the default window.
	 *
	 * @param string $start_date Start date.
	 * @param string $end_date   End date.
	 */
	private static function in_default_window( string $start_date, string $end_date ): bool {
		[ $from, $to ] = self::default_window( Input::today() );
		return $end_date >= $from && $start_date <= $to;
	}

	/**
	 * Require room for $adding more visits in the default window.
	 *
	 * @param int $adding Number of visits being added.
	 * @throws \RuntimeException When visits cannot be counted safely.
	 * @throws Domain_Error When there is no room.
	 */
	private static function assert_room( int $adding ): void {
		global $wpdb;
		[ $from, $to ] = self::default_window( Input::today() );
		Db::clear_error();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE end_date >= %s AND start_date <= %s',
				Tables::name( 'service_overseer_group_visits' ),
				$from,
				$to
			)
		);
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'Group visits could not be counted safely.' );
		}
		if ( (int) $count + $adding > self::MAX_VISITS ) {
			throw new Domain_Error( 'There are too many group visits in this period. Delete old ones first.', 409, 'too_many_visits' );
		}
	}

	/**
	 * Visits overlapping a range with their group labels, in start-date order.
	 *
	 * @param string $from        First date.
	 * @param string $to          Last date.
	 * @param bool   $active_only Only visits of active groups (the notice-board PDF);
	 *                            false lists an inactive group's visits too (the managing bundle).
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When visits cannot be read safely.
	 * @throws Domain_Error When the range holds too many visits.
	 */
	private static function visit_rows_between( string $from, string $to, bool $active_only = true ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $active_only
			? $wpdb->get_results(
				$wpdb->prepare(
					'SELECT v.*, g.label AS group_label
					 FROM %i v
					 INNER JOIN %i g ON g.id = v.group_id AND g.active = 1 AND g.deleted_at IS NULL
					 WHERE v.end_date >= %s AND v.start_date <= %s
					 ORDER BY v.start_date, v.id
					 LIMIT %d',
					Tables::name( 'service_overseer_group_visits' ),
					Tables::name( 'groups' ),
					$from,
					$to,
					self::MAX_VISITS + 1
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					'SELECT v.*, g.label AS group_label
					 FROM %i v
					 LEFT JOIN %i g ON g.id = v.group_id
					 WHERE v.end_date >= %s AND v.start_date <= %s
					 ORDER BY v.start_date, v.id
					 LIMIT %d',
					Tables::name( 'service_overseer_group_visits' ),
					Tables::name( 'groups' ),
					$from,
					$to,
					self::MAX_VISITS + 1
				),
				ARRAY_A
			);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Group visits could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_VISITS ) {
			throw new Domain_Error( 'There are too many group visits in this range. Choose a shorter range.', 409, 'too_many_visits' );
		}
		return array_values( $rows );
	}

	/**
	 * One visit row with its group label.
	 *
	 * @param string $id   Visit id.
	 * @param bool   $lock Whether to lock the row FOR UPDATE.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the visit cannot be read safely.
	 */
	private static function visit_row( string $id, bool $lock ): ?array {
		global $wpdb;
		Db::clear_error();
		$query = $lock
			? $wpdb->prepare(
				'SELECT v.*, g.label AS group_label FROM %i v LEFT JOIN %i g ON g.id = v.group_id WHERE v.id = %s LIMIT 1 FOR UPDATE',
				Tables::name( 'service_overseer_group_visits' ),
				Tables::name( 'groups' ),
				$id
			)
			: $wpdb->prepare(
				'SELECT v.*, g.label AS group_label FROM %i v LEFT JOIN %i g ON g.id = v.group_id WHERE v.id = %s LIMIT 1',
				Tables::name( 'service_overseer_group_visits' ),
				Tables::name( 'groups' ),
				$id
			);
		$row   = $wpdb->get_row( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches are prepared above.
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The group visit could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Shape one visit row for the managing bundle.
	 *
	 * @param array<string,mixed> $row Visit row with group_label.
	 * @return array<string,mixed>
	 */
	private static function shape_visit( array $row ): array {
		return array(
			'id'         => (string) $row['id'],
			'rowVersion' => (int) $row['row_version'],
			'groupId'    => (int) $row['group_id'],
			'groupName'  => self::group_label_from_row( $row ),
			'startDate'  => (string) $row['start_date'],
			'endDate'    => (string) $row['end_date'],
			'status'     => (string) $row['status'],
			'notes'      => self::decrypt_notes( $row ),
		);
	}

	/**
	 * Group label from a joined row, falling back to "Group <id>".
	 *
	 * @param array<string,mixed> $row Row with group_id and optional group_label.
	 */
	private static function group_label_from_row( array $row ): string {
		$label = trim( (string) ( $row['group_label'] ?? '' ) );
		return '' !== $label ? $label : 'Group ' . (int) $row['group_id'];
	}

	/**
	 * Decrypt private notes for the managing bundle.
	 *
	 * @param array<string,mixed> $row Visit row.
	 */
	private static function decrypt_notes( array $row ): ?string {
		$envelope = $row['notes_encrypted'] ?? null;
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			return null;
		}
		try {
			$notes = Security::decrypt_json( $envelope, self::NOTES_PURPOSE, (string) $row['id'], null )['notes'] ?? null;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'group_visits', 'notes_unreadable' );
			return null;
		}
		return is_string( $notes ) && '' !== $notes ? $notes : null;
	}

	/**
	 * Encrypt private notes bound to the visit id with no group.
	 *
	 * @param string|null $notes Plain notes.
	 * @param string      $id    Visit id.
	 */
	private static function encrypt_notes( ?string $notes, string $id ): ?string {
		return null === $notes ? null : Security::encrypt_json( array( 'notes' => $notes ), self::NOTES_PURPOSE, $id, null );
	}

	/**
	 * Require the row version the client read.
	 *
	 * @param array<string,mixed> $row   Stored visit.
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When rowVersion is missing or stale.
	 */
	private static function assert_row_version( array $row, array $input ): void {
		if ( ! array_key_exists( 'rowVersion', $input ) || null === $input['rowVersion'] ) {
			throw new Domain_Error( 'rowVersion is required to change a saved group visit.', 400, 'invalid_request' );
		}
		$version = Input::integer( $input['rowVersion'], 1, self::MAX_ROW_VERSION, 'rowVersion' );
		if ( $version !== (int) $row['row_version'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * Next row version after a write.
	 *
	 * @param array<string,mixed> $row Stored visit.
	 * @throws \RuntimeException When the version cannot grow.
	 */
	private static function next_row_version( array $row ): int {
		$version = (int) $row['row_version'];
		if ( $version < 1 || $version >= self::MAX_ROW_VERSION ) {
			throw new \RuntimeException( 'A group visit can no longer be versioned safely.' );
		}
		return $version + 1;
	}

	/**
	 * Default listing window around today.
	 *
	 * @param string $today Congregation's today.
	 * @return array{0:string,1:string}
	 */
	private static function default_window( string $today ): array {
		return array(
			self::add_days( $today, -self::DEFAULT_PAST_DAYS ),
			self::add_days( $today, self::DEFAULT_FUTURE_DAYS ),
		);
	}

	/**
	 * Requested range defaulting to the default window.
	 *
	 * @param mixed  $from_input Requested first date.
	 * @param mixed  $to_input   Requested last date.
	 * @param string $today      Congregation's today.
	 * @return array{0:string,1:string}
	 * @throws Domain_Error When the range is reversed or too long.
	 */
	private static function range( mixed $from_input, mixed $to_input, string $today ): array {
		[ $default_from, $default_to ] = self::default_window( $today );
		$from                          = null === $from_input || '' === $from_input ? $default_from : self::date( $from_input, 'from' );
		$to                            = null === $to_input || '' === $to_input ? $default_to : self::date( $to_input, 'to' );
		if ( $to < $from ) {
			throw new Domain_Error( 'The last date must not be before the first.', 400, 'invalid_request' );
		}
		if ( $to > self::add_days( $from, self::MAX_RANGE_DAYS ) ) {
			throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
		}
		return array( $from, $to );
	}

	/**
	 * Validate a Y-m-d date.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field label.
	 */
	private static function date( mixed $value, string $field ): string {
		return (string) Input::date( is_string( $value ) ? $value : '', $field );
	}

	/**
	 * Validate a status.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When the status is unknown.
	 */
	private static function status( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::STATUSES, true ) ) {
			throw new Domain_Error( 'The status must be planned, completed, postponed or cancelled.', 400, 'invalid_status' );
		}
		return $value;
	}

	/**
	 * Validate a generation interval.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When the interval is unknown.
	 */
	private static function interval( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::INTERVALS, true ) ) {
			throw new Domain_Error( 'Choose monthly, every 2 weeks, every 3 weeks, or every 4 weeks.', 400, 'invalid_interval' );
		}
		return $value;
	}

	/**
	 * Validate optional private notes.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When notes are invalid or too long.
	 */
	private static function notes( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new Domain_Error( 'The notes must be text.', 400, 'invalid_request' );
		}
		if ( mb_strlen( trim( $value ), 'UTF-8' ) > self::NOTES_MAX ) {
			throw new Domain_Error( 'The notes must be at most 4000 characters.', 400, 'notes_too_long' );
		}
		$notes = Input::textarea( trim( $value ), self::NOTES_MAX, 'notes' );
		return '' === $notes ? null : $notes;
	}

	/**
	 * Shift an ISO date by $days.
	 *
	 * @param string $date Y-m-d.
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/** Current WordPress user id, or null. */
	private static function actor(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}
}

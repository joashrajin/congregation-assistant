<?php
/**
 * Offers to host a visiting public-talk speaker.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A publisher can offer to take a visiting speaker for coffee or a meal. The
 * first offer wins: everyone else then sees that hospitality is arranged, and
 * the host can withdraw, which reopens it. An offer belongs to its talk and
 * speaker: it goes when the talk is deleted or cancelled or its speaker
 * changes, when the publisher is deleted, and 30 days after the talk.
 *
 * A talk may name the groups whose publishers may offer (since plugin
 * 0.1.192). With none named, or only groups no longer active, anyone may. An
 * offer made before the groups were named stays, and its host can withdraw.
 *
 * A host must be with the congregation and not away on the talk's date, by the
 * rule for the other weekend talk roles. A host changed here, rather than by
 * Public_Talks::update(), moves the talk's version on, so an edit screen opened
 * before shows a conflict instead of saving the old host back.
 *
 * Offers are only for a talk that is published. A host whoever plans the talks
 * chose may wait to be published like the talk's other names (Schedule_Drafts):
 * until then nobody else sees or is told that there is one. Who offers himself
 * never waits.
 */
final class Public_Talk_Hospitality {
	private const RETENTION_DAYS = 30;

	/**
	 * Each talk's hospitality as one viewer sees it.
	 *
	 * @param list<array<string,mixed>> $talks          Mobile talk projections (id, date, isLocal, status).
	 * @param string|null               $participant_id The viewer's publisher, when the device is linked to one.
	 * @param bool                      $manager        Whether the viewer manages public talks and may see the host.
	 * @param bool                      $with_drafts    Whether a host who waits to be published counts; only for whoever plans a schedule.
	 * @return array<string,array{canOffer:bool,arranged:bool,mine:bool,hostName?:string|null,groups?:list<array{id:int,label:string}>}> Keyed by talk id.
	 * @throws \RuntimeException When offers cannot be read safely.
	 */
	public static function states( array $talks, ?string $participant_id, bool $manager, bool $with_drafts = false ): array {
		$talk_ids = array_values( array_unique( array_map( static fn( array $talk ): string => (string) $talk['id'], $talks ) ) );
		$hosts    = self::hosts( $talk_ids );
		$stored   = self::offer_settings( $talk_ids );
		$groups   = self::chosen_groups( $stored );
		// The viewer's own group matters only where a talk names groups.
		$viewer_group = null !== $participant_id && array() !== $groups ? self::participant_group( $participant_id ) : null;
		$today        = self::today();
		// Nobody hosts for a weekend meeting that an event cancels, or when the circuit overseer speaks.
		$not_held = null === $participant_id ? array() : Weekend_Meetings::talks_not_held(
			array_filter( $talks, static fn( array $talk ): bool => self::offerable( $talk, $today ) )
		);
		$out      = array();
		foreach ( $talks as $talk ) {
			$id         = (string) $talk['id'];
			$host       = $hosts[ $id ] ?? null;
			$chosen     = empty( $talk['isLocal'] ) ? ( $groups[ $id ] ?? array() ) : array();
			$waits      = Public_Talks::role_waits( $stored[ $id ] ?? array(), 'speaker' );
			$host_waits = null !== $host && Public_Talks::role_waits( $stored[ $id ] ?? array(), 'hospitality_host' );
			if ( ! $with_drafts && $host_waits ) {
				// Somebody is chosen already, and an offer would be refused.
				$host  = null;
				$waits = true;
			}
			$state = array(
				'canOffer' => null !== $participant_id && ! $waits && self::offerable( $talk, $today ) && ! isset( $not_held[ $id ] ) && self::group_may_offer( $chosen, $viewer_group ),
				'arranged' => null !== $host,
				// Not while he waits: he offered nothing yet that he could take back.
				'mine'     => null !== $host && ! $host_waits && null !== $participant_id && $host['participantId'] === $participant_id,
			);
			if ( $manager ) {
				$state['hostName'] = null === $host ? null : $host['name'];
			}
			// Only these groups' publishers may offer; absent when anyone may.
			if ( array() !== $chosen ) {
				$state['groups'] = $chosen;
			}
			$out[ $id ] = $state;
		}
		return $out;
	}

	/**
	 * The host's name for each listed talk that has one, for administrators.
	 *
	 * @param string[] $talk_ids    Public-talk identifiers.
	 * @param bool     $with_drafts Whether to give a host who waits to be published.
	 * @return array<string,string> Host name keyed by talk id.
	 * @throws \RuntimeException When offers cannot be read safely.
	 */
	public static function host_names( array $talk_ids, bool $with_drafts = false ): array {
		return array_map( static fn( array $host ): string => $host['name'], self::hosts_by_talk( $talk_ids, $with_drafts ) );
	}

	/**
	 * The host's participant ID and display name for each listed talk that has one.
	 *
	 * @param string[] $talk_ids    Public-talk identifiers.
	 * @param bool     $with_drafts Whether to give a host who waits to be published: true for scheduling and whoever plans, false for what everyone sees.
	 * @return array<string,array{participantId:string,name:string}> Keyed by talk id.
	 * @throws \RuntimeException When offers cannot be read safely.
	 */
	public static function hosts_by_talk( array $talk_ids, bool $with_drafts = false ): array {
		$hosts = self::hosts( $talk_ids );
		if ( $with_drafts || array() === $hosts ) {
			return $hosts;
		}
		$stored = self::offer_settings( array_map( 'strval', array_keys( $hosts ) ) );
		return array_filter( $hosts, static fn( string $talk_id ): bool => ! Public_Talks::role_waits( $stored[ $talk_id ] ?? array(), 'hospitality_host' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * The host participant ID for a single talk, or null when none is assigned.
	 *
	 * @param string $talk_id    Public-talk identifier.
	 * @param bool   $for_update Whether to lock the row inside an active transaction.
	 * @return string|null Host participant identifier, or null.
	 * @throws \RuntimeException When the hospitality host cannot be read safely.
	 */
	public static function host_participant_id( string $talk_id, bool $for_update = false ): ?string {
		global $wpdb;
		Db::clear_error();
		$host = $for_update
			? $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE talk_id = %s FOR UPDATE', Tables::name( 'public_talk_hosts' ), $talk_id ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE talk_id = %s', Tables::name( 'public_talk_hosts' ), $talk_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The hospitality host could not be read safely.' );
		}
		if ( null === $host || '' === (string) $host ) {
			return null;
		}
		return (string) $host;
	}

	/**
	 * One talk's hospitality as one viewer sees it.
	 *
	 * @param string      $talk_id        Public-talk identifier.
	 * @param string|null $participant_id The viewer's publisher, when linked.
	 * @param bool        $manager        Whether the viewer may see the host.
	 * @param bool        $with_drafts    Whether a host who waits to be published counts, as in states().
	 * @return array{canOffer:bool,arranged:bool,mine:bool,hostName?:string|null,groups?:list<array{id:int,label:string}>}
	 * @throws \RuntimeException When the talk cannot be read safely.
	 * @throws Domain_Error When the talk does not exist.
	 */
	public static function state_for_talk( string $talk_id, ?string $participant_id, bool $manager, bool $with_drafts = false ): array {
		global $wpdb;
		Db::clear_error();
		$talk = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, date, kind, status, is_local FROM %i WHERE id = %s', Tables::name( 'public_talks' ), $talk_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk could not be read safely.' );
		}
		if ( ! is_array( $talk ) ) {
			throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
		}
		$projection = array(
			'id'         => (string) $talk['id'],
			'date'       => (string) $talk['date'],
			'status'     => (string) $talk['status'],
			'isLocal'    => 1 === (int) $talk['is_local'],
			'livestream' => Public_Talks::is_livestream( $talk ),
		);
		return self::states( array( $projection ), $participant_id, $manager, $with_drafts )[ $projection['id'] ];
	}

	/**
	 * Offer to host the visiting speaker of an upcoming talk. When the talk
	 * names groups, only a publisher of one of them may offer.
	 *
	 * @param string $participant_id The offering publisher.
	 * @param string $talk_id        Public-talk identifier.
	 * @throws Domain_Error When the talk cannot take an offer, someone else already offered, the publisher's group may not, or the publisher is not available that day.
	 */
	public static function offer( string $participant_id, string $talk_id ): void {
		$participant_id = Input::id( $participant_id, 'participantId' );
		$talk_id        = Input::id( $talk_id, 'talkId' );
		// Recording a departure and saving an away talk look for a host under this
		// lock, so an offer can't slip in between their check and their save.
		Support_Digest_Lock::with( static fn() => self::save_offer( $participant_id, $talk_id ) );
	}

	/**
	 * Check and save an offer. The caller holds the lock.
	 *
	 * @param string $participant_id The offering publisher.
	 * @param string $talk_id        Public-talk identifier.
	 * @throws Domain_Error When the offer is refused.
	 */
	private static function save_offer( string $participant_id, string $talk_id ): void {
		global $wpdb;
		Db::transaction(
			static function () use ( $wpdb, $participant_id, $talk_id ): void {
				// The publisher before the talk, as adding away dates and "Can't do this part" lock them.
				$publisher = self::locked_active_publisher( $participant_id );
				Db::clear_error();
				$talk = $wpdb->get_row(
					$wpdb->prepare( 'SELECT id, date, kind, status, is_local, hospitality_group_ids, draft_roles FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talks' ), $talk_id ),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The public talk could not be read safely.' );
				}
				if ( ! is_array( $talk ) ) {
					throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
				}
				$projection = array(
					'date'       => (string) $talk['date'],
					'status'     => (string) $talk['status'],
					'isLocal'    => 1 === (int) $talk['is_local'],
					'livestream' => Public_Talks::is_livestream( $talk ),
				);
				if ( ! self::offerable( $projection, self::today() ) ) {
					throw new Domain_Error( 'Hospitality can be offered only for an upcoming visiting speaker.', 409, 'hospitality_unavailable' );
				}
				if ( Public_Talks::role_waits( $talk, 'speaker' ) ) {
					throw new Domain_Error( 'The talk on that date is not published yet, so nobody can offer hospitality for it.', 409, 'hospitality_unavailable' );
				}
				self::assert_talk_held( $talk_id, $projection['date'] );
				$table = Tables::name( 'public_talk_hosts' );
				Db::clear_error();
				$host = $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE talk_id = %s FOR UPDATE', $table, $talk_id ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The hospitality offer could not be read safely.' );
				}
				$waits = null !== $host && Public_Talks::role_waits( $talk, 'hospitality_host' );
				if ( $participant_id === $host ) {
					if ( $waits ) {
						// He was chosen without knowing it, and now he offers himself.
						Public_Talks::advance_version( $talk_id );
						Security::require_audit( 'talk.hospitality.offer', 'public_talk', $talk_id );
					}
					return;
				}
				if ( $waits ) {
					throw new Domain_Error( 'Hospitality for this speaker is not published yet, so nobody can offer it.', 409, 'hospitality_unavailable' );
				}
				if ( null !== $host ) {
					throw new Domain_Error( 'Someone has already offered hospitality for this speaker.', 409, 'hospitality_arranged' );
				}
				// The talk is locked, so the groups it names can't change meanwhile.
				$stored = (string) ( $talk['hospitality_group_ids'] ?? '' );
				if ( '' !== $stored ) {
					$chosen = self::active_groups( $stored, Groups::labels_and_choices()['choices'] );
					if ( ! self::group_may_offer( $chosen, self::participant_group( $participant_id ) ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
						throw new Domain_Error( self::groups_only_message( $chosen ), 403, 'hospitality_group_only' );
					}
				}
				if ( null === $publisher || ! self::free_on( $publisher, $projection['date'] ) ) {
					// The code whose message the Android app shows word for word.
					throw new Domain_Error( "You can't offer hospitality for this speaker, because you are away or not with the congregation on that date.", 409, 'talk_assignee_ineligible' );
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'talk_id'        => $talk_id,
							'participant_id' => $participant_id,
							'created_at'     => Input::now(),
						)
					),
					'The hospitality offer could not be saved.'
				);
				Public_Talks::advance_version( $talk_id );
				Security::require_audit( 'talk.hospitality.offer', 'public_talk', $talk_id );
			}
		);
	}

	/**
	 * Withdraw this publisher's own offer, which reopens hospitality.
	 *
	 * @param string $participant_id The publisher who offered.
	 * @param string $talk_id        Public-talk identifier.
	 */
	public static function withdraw( string $participant_id, string $talk_id ): void {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$talk_id        = Input::id( $talk_id, 'talkId' );
		Db::transaction(
			static function () use ( $wpdb, $participant_id, $talk_id ): void {
				if ( Public_Talks::role_waits( self::lock_talk( $talk_id ), 'hospitality_host' ) ) {
					// Whoever plans the talks chose the host, who does not know of it yet: nobody offered.
					return;
				}
				Db::clear_error();
				$deleted = $wpdb->delete(
					Tables::name( 'public_talk_hosts' ),
					array(
						'talk_id'        => $talk_id,
						'participant_id' => $participant_id,
					),
					array( '%s', '%s' )
				);
				if ( false === $deleted || Db::has_error() ) {
					throw new \RuntimeException( 'The hospitality offer could not be withdrawn.' );
				}
				if ( $deleted > 0 ) {
					Public_Talks::advance_version( $talk_id );
					Security::require_audit( 'talk.hospitality.withdraw', 'public_talk', $talk_id );
				}
			}
		);
	}

	/**
	 * Assign a hospitality host for an upcoming visiting speaker talk on behalf
	 * of a coordinator, replacing any existing host.
	 *
	 * @param string $talk_id        Public-talk identifier.
	 * @param string $participant_id Target host publisher identifier.
	 * @throws Domain_Error When the talk cannot take a host, or the publisher is missing, inactive or not available on its date.
	 * @throws \RuntimeException When the talk or host cannot be read or written safely.
	 */
	public static function assign( string $talk_id, string $participant_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$talk_id        = Input::id( $talk_id, 'talkId' );
		$participant_id = Input::id( $participant_id, 'hospitalityHostId' );
		// Under the lock Publish takes too, so that the month is not published in between.
		$saved = Support_Digest_Lock::with(
			static fn(): ?array => Db::transaction(
				static function () use ( $wpdb, $talk_id, $participant_id ): ?array {
					Db::clear_error();
					$talk = $wpdb->get_row(
						$wpdb->prepare( 'SELECT id, date, kind, status, is_local, draft_roles FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talks' ), $talk_id ),
						ARRAY_A
					);
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The public talk could not be read safely.' );
					}
					if ( ! is_array( $talk ) ) {
						throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
					}
					$date       = (string) $talk['date'];
					$projection = array(
						'date'       => $date,
						'status'     => (string) $talk['status'],
						'isLocal'    => 1 === (int) $talk['is_local'],
						'livestream' => Public_Talks::is_livestream( $talk ),
					);
					$previous   = self::host_participant_id( $talk_id, true );
					if ( ! self::assign_in_transaction( $talk_id, $participant_id, $projection ) ) {
						return null;
					}
					// In place of a host who waits the next one waits too, also in a published month.
					$waited = null !== $previous && Public_Talks::role_waits( $talk, 'hospitality_host' );
					$waits  = $waited || Schedule_Drafts::waits( Schedule_Drafts::PUBLIC_TALKS, Schedule_Drafts::month_of( $date ) );
					Public_Talks::advance_version( $talk_id, $waits );
					return array(
						'date'    => $date,
						'removed' => $waited ? null : $previous,
						'told'    => ! $waits,
					);
				}
			)
		);
		if ( null === $saved ) {
			return;
		}
		$events = array();
		if ( null !== $saved['removed'] ) {
			$events[] = array(
				'recipientId'    => $saved['removed'],
				'kind'           => 'assignment_removed',
				'category'       => 'public_talk',
				'label'          => 'Hospitality host',
				'occurrenceDate' => $saved['date'],
				'previousDate'   => null,
				'context'        => '',
			);
		}
		if ( $saved['told'] ) {
			$events[] = array(
				'recipientId'    => $participant_id,
				'kind'           => 'assignment_assigned',
				'category'       => 'public_talk',
				'label'          => 'Hospitality host',
				'occurrenceDate' => $saved['date'],
				'previousDate'   => null,
				'context'        => '',
			);
		}
		Notifications::queue_assignment_events( $events );
	}

	/**
	 * Clear a talk's hospitality host on behalf of a coordinator.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @throws Domain_Error When the talk does not exist.
	 * @throws \RuntimeException When the talk or host cannot be read or removed safely.
	 */
	public static function clear( string $talk_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$talk_id       = Input::id( $talk_id, 'talkId' );
		$previous_host = null;
		$talk_date     = '';
		$cleared       = false;
		$waited        = false;
		Db::transaction(
			static function () use ( $wpdb, $talk_id, &$previous_host, &$talk_date, &$cleared, &$waited ): void {
				Db::clear_error();
				$talk = $wpdb->get_row(
					$wpdb->prepare( 'SELECT id, date, kind, status, is_local, draft_roles FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talks' ), $talk_id ),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The public talk could not be read safely.' );
				}
				if ( ! is_array( $talk ) ) {
					throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
				}
				$talk_date     = (string) $talk['date'];
				$previous_host = self::host_participant_id( $talk_id, true );
				$waited        = Public_Talks::role_waits( $talk, 'hospitality_host' );
				$cleared       = self::clear_in_transaction( $talk_id );
				if ( $cleared ) {
					Public_Talks::advance_version( $talk_id );
				}
			}
		);
		if ( ! $cleared || null === $previous_host || $waited ) {
			return;
		}
		Notifications::queue_assignment_events(
			array(
				array(
					'recipientId'    => $previous_host,
					'kind'           => 'assignment_removed',
					'category'       => 'public_talk',
					'label'          => 'Hospitality host',
					'occurrenceDate' => $talk_date,
					'previousDate'   => null,
					'context'        => '',
				),
			)
		);
	}

	/**
	 * Assign or replace a talk's hospitality host inside an active transaction.
	 * The caller moves the talk's version on, and says whether he waits to be
	 * published.
	 *
	 * @param string              $talk_id        Public-talk identifier.
	 * @param string              $participant_id Target host publisher identifier.
	 * @param array<string,mixed> $talk           Talk projection with date, status, and isLocal.
	 * @return bool True when the host row was inserted or changed, false when already assigned to the same host.
	 * @throws Domain_Error When the talk cannot take a host, or the publisher is missing, inactive or not available on its date.
	 */
	public static function assign_in_transaction( string $talk_id, string $participant_id, array $talk ): bool {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$talk_id        = Input::id( $talk_id, 'talkId' );
		$participant_id = Input::id( $participant_id, 'hospitalityHostId' );
		if ( ! self::offerable( $talk, self::today() ) ) {
			throw new Domain_Error( 'Hospitality can be assigned only for an upcoming visiting speaker.', 409, 'hospitality_unavailable' );
		}
		self::assert_talk_held( $talk_id, (string) $talk['date'] );
		self::assert_host_available( $participant_id, (string) $talk['date'] );
		$table   = Tables::name( 'public_talk_hosts' );
		$current = self::host_participant_id( $talk_id, true );
		if ( $participant_id === $current ) {
			return false;
		}
		if ( null === $current ) {
			Db::assert_write(
				$wpdb->insert(
					$table,
					array(
						'talk_id'        => $talk_id,
						'participant_id' => $participant_id,
						'created_at'     => Input::now(),
					)
				),
				'The hospitality host could not be saved.'
			);
		} else {
			Db::assert_write(
				$wpdb->update(
					$table,
					array(
						'participant_id' => $participant_id,
						'created_at'     => Input::now(),
					),
					array( 'talk_id' => $talk_id ),
					array( '%s', '%s' ),
					array( '%s' )
				),
				'The hospitality host could not be updated.'
			);
		}
		Security::require_audit( 'talk.hospitality.assign', 'public_talk', $talk_id );
		return true;
	}

	/**
	 * Clear a talk's hospitality host inside an active transaction.
	 * The caller moves the talk's version on.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @return bool True when a host row was removed.
	 * @throws \RuntimeException When the host row cannot be removed.
	 */
	public static function clear_in_transaction( string $talk_id ): bool {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$talk_id = Input::id( $talk_id, 'talkId' );
		Db::clear_error();
		$deleted = $wpdb->delete( Tables::name( 'public_talk_hosts' ), array( 'talk_id' => $talk_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The hospitality host could not be cleared.' );
		}
		if ( $deleted > 0 ) {
			Security::require_audit( 'talk.hospitality.clear', 'public_talk', $talk_id );
			return true;
		}
		return false;
	}

	/**
	 * Drop a talk's offer: it was for a speaker who is no longer coming.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @throws \RuntimeException When the offer cannot be removed.
	 */
	public static function release_for_talk( string $talk_id ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->delete( Tables::name( 'public_talk_hosts' ), array( 'talk_id' => $talk_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The hospitality offer could not be released.' );
		}
	}

	/**
	 * Drop every offer a deleted publisher made.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the offers cannot be removed.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		$table = Tables::name( 'public_talk_hosts' );
		Db::clear_error();
		// Only read here: each talk is locked before its host, as a withdrawal does.
		$talk_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT talk_id FROM %i WHERE participant_id = %s ORDER BY BINARY talk_id', $table, $participant_id ) );
		if ( Db::has_error() || ! is_array( $talk_ids ) ) {
			throw new \RuntimeException( 'The hospitality offers could not be read safely.' );
		}
		foreach ( $talk_ids as $talk_id ) {
			self::lock_talk( (string) $talk_id );
		}
		$deleted = $wpdb->delete( $table, array( 'participant_id' => $participant_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The hospitality offers could not be removed.' );
		}
		foreach ( $talk_ids as $talk_id ) {
			Public_Talks::advance_version( (string) $talk_id );
		}
	}

	/**
	 * Delete offers for talks more than 30 days past, and any whose talk is gone.
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_retention(): void {
		global $wpdb;
		$hosts  = Tables::name( 'public_talk_hosts' );
		$talks  = Tables::name( 'public_talks' );
		$cutoff = current_datetime()->modify( '-' . self::RETENTION_DAYS . ' days' )->format( 'Y-m-d' );
		Db::clear_error();
		// STRAIGHT_JOIN locks a talk before its host, as every other change does.
		$wpdb->query( $wpdb->prepare( 'DELETE host FROM %i talk STRAIGHT_JOIN %i host ON host.talk_id = talk.id WHERE talk.date < %s', $talks, $hosts, $cutoff ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Old hospitality offers could not be removed.' );
		}
		// An offer whose talk is gone has no talk to lock first, so it is looked up without locks.
		$left_behind = $wpdb->get_col( $wpdb->prepare( 'SELECT host.talk_id FROM %i host LEFT JOIN %i talk ON talk.id = host.talk_id WHERE talk.id IS NULL', $hosts, $talks ) );
		if ( Db::has_error() || ! is_array( $left_behind ) ) {
			throw new \RuntimeException( 'Old hospitality offers could not be removed.' );
		}
		foreach ( $left_behind as $talk_id ) {
			self::release_for_talk( (string) $talk_id );
		}
	}

	/**
	 * An offer is possible for an upcoming, not cancelled talk by a visiting speaker.
	 *
	 * @param array<string,mixed> $talk  Talk with date, status and isLocal, and livestream when nobody speaks.
	 * @param string              $today Site date.
	 */
	private static function offerable( array $talk, string $today ): bool {
		return empty( $talk['isLocal'] )
			&& empty( $talk['livestream'] )
			&& 'cancelled' !== (string) ( $talk['status'] ?? '' )
			&& (string) ( $talk['date'] ?? '' ) >= $today;
	}

	/**
	 * Refuse a host for a talk whose speaker does not speak. The circuit
	 * overseer's own talk may have one.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @param string $date    The talk's date.
	 * @throws Domain_Error When the meeting is cancelled, or the circuit overseer speaks.
	 */
	private static function assert_talk_held( string $talk_id, string $date ): void {
		$parts = Weekend_Meetings::talks_not_held(
			array(
				array(
					'id'   => $talk_id,
					'date' => $date,
				),
			)
		)[ $talk_id ] ?? null;
		if ( Weekend_Meetings::SPEAKER_ONLY === $parts ) {
			throw new Domain_Error( 'The circuit overseer gives the talk on that weekend, so nobody needs to host the speaker.', 409, 'hospitality_unavailable' );
		}
		if ( null !== $parts ) {
			throw new Domain_Error( 'The weekend meeting on that date is cancelled, so nobody needs to host the speaker.', 409, 'hospitality_unavailable' );
		}
	}

	/**
	 * What limits the offers for each listed talk: the groups it names, and
	 * which of its names wait to be published. A talk with neither is left out.
	 *
	 * @param string[] $talk_ids Public-talk identifiers.
	 * @return array<string,array<string,mixed>> hospitality_group_ids and draft_roles, keyed by talk id.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function offer_settings( array $talk_ids ): array {
		global $wpdb;
		if ( array() === $talk_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $talk_ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per talk id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per talk id.
				"SELECT id, hospitality_group_ids, draft_roles FROM %i WHERE (hospitality_group_ids <> '' OR draft_roles <> '') AND id IN ($placeholders)",
				Tables::name( 'public_talks' ),
				...$talk_ids
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Hospitality groups could not be read safely.' );
		}
		return array_column( $rows, null, 'id' );
	}

	/**
	 * The active groups each talk names for hospitality, in display order.
	 * Talks that name none, or only groups no longer active, are left out:
	 * anyone may offer for them.
	 *
	 * @param array<string,array<string,mixed>> $stored offer_settings().
	 * @return array<string,list<array{id:int,label:string}>> Keyed by talk id.
	 * @throws \RuntimeException When the groups cannot be read safely.
	 */
	private static function chosen_groups( array $stored ): array {
		$named = array_filter( array_map( static fn( array $row ): string => (string) ( $row['hospitality_group_ids'] ?? '' ), $stored ) );
		if ( array() === $named ) {
			return array();
		}
		$choices = Groups::labels_and_choices()['choices'];
		return array_filter( array_map( static fn( string $groups ): array => self::active_groups( $groups, $choices ), $named ) );
	}

	/**
	 * The groups a talk names that are still active, in display order.
	 *
	 * @param string                           $stored  The talk's hospitality_group_ids.
	 * @param list<array{id:int,label:string}> $choices The active groups, in display order.
	 * @return list<array{id:int,label:string}>
	 */
	public static function active_groups( string $stored, array $choices ): array {
		$named = array_fill_keys( Public_Talks::stored_hospitality_group_ids( $stored ), true );
		return array_values( array_filter( $choices, static fn( array $group ): bool => isset( $named[ $group['id'] ] ) ) );
	}

	/**
	 * Anyone may offer when no group is named; otherwise a publisher of one of them.
	 *
	 * @param list<array{id:int,label:string}> $chosen The talk's active groups.
	 * @param int|null                         $group  The publisher's group, if any.
	 */
	private static function group_may_offer( array $chosen, ?int $group ): bool {
		return array() === $chosen || ( null !== $group && in_array( $group, array_column( $chosen, 'id' ), true ) );
	}

	/**
	 * Why a publisher of another group can't offer: "Only publishers in Group 2 or Group 3 …".
	 *
	 * @param list<array{id:int,label:string}> $chosen The talk's active groups (at least one).
	 */
	private static function groups_only_message( array $chosen ): string {
		$labels = array_column( $chosen, 'label' );
		$last   = array_pop( $labels );
		$named  = array() === $labels ? (string) $last : implode( ', ', $labels ) . ' or ' . $last;
		return 'Only publishers in ' . $named . ' can offer hospitality for this speaker.';
	}

	/**
	 * Confirm that a publisher can host a visiting speaker on the talk's date.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param string $date           The talk's date.
	 * @throws Domain_Error When the publisher is missing, inactive or not available that day.
	 */
	public static function assert_host_available( string $participant_id, string $date ): void {
		$publisher = self::locked_active_publisher( $participant_id );
		if ( null === $publisher ) {
			throw new Domain_Error( 'The selected hospitality host is not an active publisher.', 400, 'invalid_hospitality_host' );
		}
		if ( ! self::free_on( $publisher, $date ) ) {
			throw new Domain_Error( 'Hospitality host must be with the congregation and available on the date of the talk.', 409, 'talk_assignee_ineligible' );
		}
	}

	/**
	 * Lock an active publisher's row, as the other talk roles do, or null when missing or inactive.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	private static function locked_active_publisher( string $participant_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'participants' ), $participant_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The hospitality host could not be verified safely.' );
		}
		return is_array( $row ) && 1 === (int) ( $row['active'] ?? 0 ) ? $row : null;
	}

	/**
	 * Whether a publisher is with the congregation, not away and not giving a
	 * talk elsewhere on a date.
	 *
	 * @param array<string,mixed> $publisher Participant database row.
	 * @param string              $date      The talk's date.
	 */
	private static function free_on( array $publisher, string $date ): bool {
		return Public_Talks::available_for_talk( Participants::rules_row( $publisher ), $date, Public_Talks::is_weekend_date( $date ) )
			&& ! in_array( (string) $publisher['id'], Public_Talk_Away::participant_ids_on( $date ), true );
	}

	/**
	 * Lock a talk before its host, the order in which every change takes them.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @return array<string,mixed> Its draft_roles; empty when the talk is gone.
	 * @throws \RuntimeException When the talk cannot be locked.
	 */
	private static function lock_talk( string $talk_id ): array {
		global $wpdb;
		Db::clear_error();
		$roles = $wpdb->get_var( $wpdb->prepare( 'SELECT draft_roles FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talks' ), $talk_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk could not be read safely.' );
		}
		return null === $roles ? array() : array( 'draft_roles' => (string) $roles );
	}

	/**
	 * The publisher's group, or null when they have none.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	private static function participant_group( string $participant_id ): ?int {
		global $wpdb;
		Db::clear_error();
		$group = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( "The publisher's group could not be read safely." );
		}
		return null === $group || '' === $group || 0 === (int) $group ? null : (int) $group;
	}

	/**
	 * The host of each listed talk.
	 *
	 * @param string[] $talk_ids Public-talk identifiers.
	 * @return array<string,array{participantId:string,name:string}>
	 * @throws \RuntimeException When offers cannot be read safely.
	 */
	private static function hosts( array $talk_ids ): array {
		global $wpdb;
		if ( array() === $talk_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $talk_ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per talk id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per talk id.
				"SELECT host.talk_id, host.participant_id, person.first_name, person.last_name FROM %i host LEFT JOIN %i person ON person.id = host.participant_id WHERE host.talk_id IN ($placeholders)",
				Tables::name( 'public_talk_hosts' ),
				Tables::name( 'participants' ),
				...$talk_ids
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Hospitality offers could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['talk_id'] ] = array(
				'participantId' => (string) $row['participant_id'],
				'name'          => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** The congregation's date. */
	private static function today(): string {
		return current_datetime()->format( 'Y-m-d' );
	}
}

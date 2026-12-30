<?php
/**
 * Public-talk outline catalogue, speaker links, and outline suggestions.
 *
 * The public talk overseer assigns outlines directly. When the congregation
 * turns suggestions on, an approved speaker may submit a replacement list.
 * That list stays pending until the overseer accepts or rejects it. An
 * overseer edit never waits for approval.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Generic.Commenting,Squiz.Commenting -- Signatures name the parameters; the class docblock describes the behaviour.

/** Catalogue, speaker outlines, visiting speakers, and suggestion review. */
final class Public_Talk_Outlines {
	public const MAX_PER_SPEAKER    = 80;
	public const SUGGESTIONS_OPTION = 'clm_public_talk_outline_suggestions';
	private const CONTACT_PURPOSE   = 'talk.visiting_contact';

	/** Whether approved speakers may submit outline suggestions. Default off. */
	public static function suggestions_enabled(): bool {
		return '1' === (string) get_option( self::SUGGESTIONS_OPTION, '0' );
	}

	/**
	 * Turn outline suggestions on or off. Existing pending rows are kept.
	 *
	 * @return array{enabled:bool}
	 */
	public static function set_suggestions_enabled( bool $enabled ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		update_option( self::SUGGESTIONS_OPTION, $enabled ? '1' : '0', false );
		Security::require_audit( 'talk.outline_suggestions', 'settings', self::SUGGESTIONS_OPTION );
		return array( 'enabled' => self::suggestions_enabled() );
	}

	/** Whether this publisher is a current publisher marked as an approved public speaker. */
	public static function is_approved( string $participant_id ): bool {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT is_approved_public_speaker, active, leave_date FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Public speaker approval could not be read.' );
		}
		return is_array( $row ) && 1 === (int) $row['is_approved_public_speaker'] && self::is_current( $row );
	}

	/**
	 * Active, and on or before the leave date (the last day, in site time).
	 *
	 * @param array<string,mixed> $row Participant row with active and leave_date.
	 */
	private static function is_current( array $row ): bool {
		return 1 === (int) ( $row['active'] ?? 0 )
			&& ( empty( $row['leave_date'] ) || (string) $row['leave_date'] >= Input::today() );
	}

	/**
	 * @return list<string>
	 */
	public static function participant_outline_ids( string $participant_id ): array {
		$links = self::links_for( Tables::name( 'public_talk_speaker_outlines' ), 'participant_id', array( $participant_id ) );
		return $links[ $participant_id ] ?? array();
	}

	/**
	 * Remove a deleted publisher's outline links and suggestions. The caller holds the transaction.
	 *
	 * @throws \RuntimeException When a delete fails.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		foreach ( array( 'public_talk_speaker_outlines', 'public_talk_outline_suggestions' ) as $suffix ) {
			Db::clear_error();
			$deleted = $wpdb->delete( Tables::name( $suffix ), array( 'participant_id' => $participant_id ), array( '%s' ) );
			if ( false === $deleted || Db::has_error() ) {
				throw new \RuntimeException( 'The speaker outlines could not be removed.' );
			}
		}
	}

	/**
	 * How many weeks to leave before an outline is given here again, within the auto-fill's limits.
	 */
	public static function repeat_weeks(): int {
		$filtered = apply_filters( 'clm_overseer_public_talk_repeat_weeks', Public_Talk_Autofill::DEFAULT_REPEAT_WEEKS );
		$weeks    = is_numeric( $filtered ) ? (int) $filtered : Public_Talk_Autofill::DEFAULT_REPEAT_WEEKS;
		return max( Public_Talk_Autofill::MIN_REPEAT_WEEKS, min( Public_Talk_Autofill::MAX_REPEAT_WEEKS, $weeks ) );
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public static function list_outlines(): array {
		Security::require_cap( 'clm_manage_public_talks' );
		return array_map( array( self::class, 'shape_outline' ), self::outline_rows() );
	}

	/**
	 * The catalogue with the talks at our own hall that used each outline, for the talk dialog in
	 * WordPress and in the apps. Away talks are not in it: another congregation heard those.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function list_outlines_with_uses(): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$outlines = self::outline_rows();
		$uses     = self::outline_uses( $outlines );
		return array_map(
			static fn( array $row ): array => self::shape_outline( $row ) + array( 'uses' => $uses[ (string) $row['id'] ] ?? array() ),
			$outlines
		);
	}

	/**
	 * @param array<string,mixed> $input Number and title.
	 * @return array<string,mixed>
	 */
	public static function create_outline( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$number = Input::integer( $input['number'] ?? null, 1, 999, 'number' );
		$title  = Input::text( $input['title'] ?? '', 200, 'title', true );
		self::assert_number_free( $number, null );
		$id  = Input::uuid();
		$now = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $id, $number, $title, $now ): void {
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_talk_outlines' ),
						array(
							'id'             => $id,
							'outline_number' => $number,
							'title'          => $title,
							'active'         => 1,
							'origin'         => 'custom',
							'seed_number'    => null,
							'title_edited'   => 0,
							'number_edited'  => 0,
							'created_at'     => $now,
							'updated_at'     => $now,
						)
					)
				);
				Security::require_audit( 'talk.outline_create', 'public_talk_outline', $id );
			}
		);
		return self::shape_outline( self::outline_row( $id ) );
	}

	/**
	 * Rename, renumber, or retire an outline. History keeps the outline id.
	 *
	 * @param array<string,mixed> $input Number, title, and active, each optional.
	 * @return array<string,mixed>
	 */
	public static function update_outline( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id = Input::id( $id, 'outlineId' );
		Db::transaction(
			static function () use ( $wpdb, $id, $input ): void {
				$row  = self::lock_outline( $id );
				$data = array( 'updated_at' => Input::now() );
				if ( array_key_exists( 'number', $input ) ) {
					$number = Input::integer( $input['number'], 1, 999, 'number' );
					if ( $number !== (int) $row['outline_number'] ) {
						self::assert_number_free( $number, $id );
						$data['outline_number'] = $number;
						$data['number_edited']  = 1;
					}
				}
				if ( array_key_exists( 'title', $input ) ) {
					$title = Input::text( $input['title'], 200, 'title', true );
					if ( $title !== (string) $row['title'] ) {
						$data['title']        = $title;
						$data['title_edited'] = 1;
					}
				}
				if ( array_key_exists( 'active', $input ) ) {
					$data['active'] = (int) Input::boolean( $input['active'], 'active' );
				}
				Db::assert_write(
					$wpdb->update( Tables::name( 'public_talk_outlines' ), $data, array( 'id' => $id ) ),
					'The outline could not be updated.'
				);
				Security::require_audit( 'talk.outline_update', 'public_talk_outline', $id );
			}
		);
		return self::shape_outline( self::outline_row( $id ) );
	}

	/**
	 * Outline for a new or edited talk. A retired outline may stay on the talk
	 * that already uses it, and cannot be chosen for another.
	 *
	 * @return array{id:string,number:int,title:string,active:bool}
	 */
	public static function require_for_assignment( string $id, ?string $current_outline_id ): array {
		$row  = self::outline_row( Input::id( $id, 'outlineId' ) );
		$same = null !== $current_outline_id && hash_equals( (string) $row['id'], $current_outline_id );
		if ( 1 !== (int) $row['active'] && ! $same ) {
			throw new Domain_Error( 'That outline is retired. Choose an active outline or a custom title.', 400, 'outline_inactive' );
		}
		return array(
			'id'     => (string) $row['id'],
			'number' => (int) $row['outline_number'],
			'title'  => (string) $row['title'],
			'active' => 1 === (int) $row['active'],
		);
	}

	/**
	 * Active outlines keyed by number, for import and auto-fill.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public static function active_by_number(): array {
		$out = array();
		foreach ( self::outline_rows() as $row ) {
			if ( 1 !== (int) $row['active'] ) {
				continue;
			}
			$out[ (int) $row['outline_number'] ] = array(
				'id'    => (string) $row['id'],
				'title' => (string) $row['title'],
			);
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $input approved and outlineIds, each optional.
	 * @return array<string,mixed>
	 */
	public static function save_speaker( string $participant_id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$participant_id = Input::id( $participant_id, 'participantId' );
		$outline_ids    = array_key_exists( 'outlineIds', $input ) ? self::normalize_outline_ids( $input['outlineIds'] ) : null;
		$approved       = array_key_exists( 'approved', $input ) ? Input::boolean( $input['approved'], 'approved' ) : null;
		Db::transaction(
			static function () use ( $wpdb, $participant_id, $outline_ids, $approved ): void {
				$row = self::lock_participant( $participant_id );
				// A save that leaves the approval as it is (the WordPress dialog and app 0.43.0 send
				// it every time) is not an approval, so it can still clear a departed brother's outlines.
				if ( null !== $approved && ( 1 === (int) $row['is_approved_public_speaker'] ) !== $approved ) {
					self::assert_can_approve( $row, $approved );
					Db::assert_write(
						$wpdb->update(
							Tables::name( 'participants' ),
							array(
								'is_approved_public_speaker' => (int) $approved,
								'updated_at' => Input::now(),
							),
							array( 'id' => $participant_id )
						),
						'Public speaker approval could not be saved.'
					);
				}
				if ( null !== $outline_ids ) {
					self::assert_can_link_speaker( $row, $outline_ids );
					self::replace_links(
						Tables::name( 'public_talk_speaker_outlines' ),
						'participant_id',
						$participant_id,
						$outline_ids,
						self::linkable_outline_ids( $participant_id, Tables::name( 'public_talk_speaker_outlines' ), 'participant_id' )
					);
				}
				Security::require_audit( 'talk.speaker_outlines', 'participant', $participant_id );
			}
		);
		return self::speaker_projection( $participant_id );
	}

	/**
	 * @param array<string,mixed> $input Name, congregation, contact, outlineIds.
	 * @return array<string,mixed>
	 */
	public static function create_visiting( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$name         = Input::text( $input['name'] ?? '', 120, 'name', true );
		$congregation = Input::text( $input['congregation'] ?? '', 120, 'congregation', true );
		$contact      = Input::text( $input['contact'] ?? '', 190, 'contact' );
		$outline_ids  = self::normalize_outline_ids( $input['outlineIds'] ?? array() );
		$id           = Input::uuid();
		$now          = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $id, $name, $congregation, $contact, $outline_ids, $now ): void {
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_talk_visiting_speakers' ),
						array(
							'id'                => $id,
							'name'              => $name,
							'congregation'      => $congregation,
							'contact_encrypted' => self::encrypt_contact( $id, $contact ),
							'active'            => 1,
							'created_at'        => $now,
							'updated_at'        => $now,
						)
					)
				);
				self::replace_links(
					Tables::name( 'public_talk_visiting_outlines' ),
					'visiting_speaker_id',
					$id,
					$outline_ids,
					self::linkable_outline_ids( $id, Tables::name( 'public_talk_visiting_outlines' ), 'visiting_speaker_id' )
				);
				Security::require_audit( 'talk.visiting_speaker_create', 'public_talk_visiting_speaker', $id );
			}
		);
		return self::visiting_projection( self::visiting_row( $id ), self::links_for( Tables::name( 'public_talk_visiting_outlines' ), 'visiting_speaker_id', array( $id ) )[ $id ] ?? array() );
	}

	/**
	 * @param array<string,mixed> $input Name, congregation, contact, active, outlineIds.
	 * @return array<string,mixed>
	 */
	public static function update_visiting( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id = Input::id( $id, 'visitingSpeakerId' );
		Db::transaction(
			static function () use ( $wpdb, $id, $input ): void {
				$row  = self::lock_visiting( $id );
				$data = array( 'updated_at' => Input::now() );
				foreach ( array(
					'name'         => 120,
					'congregation' => 120,
				) as $key => $max ) {
					if ( array_key_exists( $key, $input ) ) {
						$data[ $key ] = Input::text( $input[ $key ], $max, $key, true );
					}
				}
				if ( array_key_exists( 'contact', $input ) ) {
					$data['contact_encrypted'] = self::encrypt_contact( $id, Input::text( $input['contact'], 190, 'contact' ) );
				}
				if ( array_key_exists( 'active', $input ) ) {
					$data['active'] = (int) Input::boolean( $input['active'], 'active' );
				}
				Db::assert_write(
					$wpdb->update( Tables::name( 'public_talk_visiting_speakers' ), $data, array( 'id' => $id ) ),
					'The visiting speaker could not be updated.'
				);
				if ( array_key_exists( 'outlineIds', $input ) ) {
					$outline_ids = self::normalize_outline_ids( $input['outlineIds'] );
					self::replace_links(
						Tables::name( 'public_talk_visiting_outlines' ),
						'visiting_speaker_id',
						$id,
						$outline_ids,
						self::linkable_outline_ids( $id, Tables::name( 'public_talk_visiting_outlines' ), 'visiting_speaker_id' )
					);
				}
				unset( $row );
				Security::require_audit( 'talk.visiting_speaker_update', 'public_talk_visiting_speaker', $id );
			}
		);
		$links = self::links_for( Tables::name( 'public_talk_visiting_outlines' ), 'visiting_speaker_id', array( $id ) );
		return self::visiting_projection( self::visiting_row( $id ), $links[ $id ] ?? array() );
	}

	/**
	 * Active visiting speaker used when a talk is linked to the directory.
	 *
	 * @return array{id:string,name:string,congregation:string}
	 */
	public static function require_active_visiting( string $id ): array {
		$row = self::visiting_row( Input::id( $id, 'visitingSpeakerId' ) );
		if ( 1 !== (int) $row['active'] ) {
			throw new Domain_Error( 'That visiting speaker is no longer active.', 400, 'visiting_speaker_inactive' );
		}
		return array(
			'id'           => (string) $row['id'],
			'name'         => (string) $row['name'],
			'congregation' => (string) $row['congregation'],
		);
	}

	/**
	 * Everything the overseer screen shows, except the week-by-week auto-fill.
	 *
	 * @param bool $with_uses Also the talks here that used each outline, and the repeat gap: the apps' talk dialog.
	 * @return array<string,mixed>
	 */
	public static function bundle( bool $with_uses = false ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$speakers       = self::speaker_rows();
		$ids            = array_map( static fn( array $row ): string => (string) $row['id'], $speakers );
		$links          = self::links_for( Tables::name( 'public_talk_speaker_outlines' ), 'participant_id', $ids );
		$visiting       = self::visiting_rows();
		$visiting_ids   = array_map( static fn( array $row ): string => (string) $row['id'], $visiting );
		$visiting_links = self::links_for( Tables::name( 'public_talk_visiting_outlines' ), 'visiting_speaker_id', $visiting_ids );
		return array(
			'suggestionsEnabled' => self::suggestions_enabled(),
			'outlines'           => $with_uses ? self::list_outlines_with_uses() : self::list_outlines(),
			'speakers'           => array_map(
				static fn( array $row ): array => self::shape_speaker( $row, $links[ (string) $row['id'] ] ?? array() ),
				$speakers
			),
			'visitingSpeakers'   => array_map(
				static fn( array $row ): array => self::visiting_projection( $row, $visiting_links[ (string) $row['id'] ] ?? array() ),
				$visiting
			),
			'suggestions'        => self::pending_suggestions(),
		) + ( $with_uses ? array( 'repeatWeeks' => self::repeat_weeks() ) : array() );
	}

	/**
	 * The approved speaker's own outlines and the active catalogue.
	 *
	 * @return array<string,mixed>
	 */
	public static function own( string $participant_id ): array {
		self::assert_own_speaker( $participant_id );
		$selected = self::participant_outline_ids( $participant_id );
		return array(
			'enabled'  => true,
			'approved' => true,
			'outlines' => array_values(
				array_filter(
					array_map( array( self::class, 'shape_outline' ), self::outline_rows() ),
					static fn( array $outline ): bool => true === $outline['active'] || in_array( $outline['id'], $selected, true )
				)
			),
			'selected' => $selected,
			'pending'  => self::pending_ids_for( $participant_id ),
		);
	}

	/**
	 * Replace this speaker's pending suggestion. Nothing is assigned until review.
	 *
	 * @param list<mixed> $outline_ids
	 * @return array<string,mixed>
	 */
	public static function submit_own( string $participant_id, array $outline_ids ): array {
		global $wpdb;
		$participant_id = self::assert_own_speaker( $participant_id );
		$outline_ids    = self::normalize_outline_ids( $outline_ids );
		$active         = array();
		foreach ( self::outline_rows() as $row ) {
			if ( 1 === (int) $row['active'] ) {
				$active[ (string) $row['id'] ] = true;
			}
		}
		foreach ( $outline_ids as $outline_id ) {
			if ( ! isset( $active[ $outline_id ] ) ) {
				throw new Domain_Error( 'Choose outlines from the active catalogue.', 400, 'outline_inactive' );
			}
		}
		$id = Input::uuid();
		Db::transaction(
			static function () use ( $wpdb, $participant_id, $outline_ids, $id ): void {
				// A participant phone has no WordPress user, so this lock has no
				// group check: the device binding and assert_own_speaker authorise it.
				$row = self::lock_participant_row( $participant_id );
				if ( 1 !== (int) $row['is_approved_public_speaker'] || ! self::is_current( $row ) ) {
					throw new Domain_Error( 'Only approved public speakers can choose outlines.', 403, 'not_approved_public_speaker' );
				}
				Db::clear_error();
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i WHERE participant_id = %s AND status = 'pending'",
						Tables::name( 'public_talk_outline_suggestions' ),
						$participant_id
					)
				);
				if ( false === $deleted || Db::has_error() ) {
					throw new \RuntimeException( 'The previous outline suggestion could not be replaced.' );
				}
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_talk_outline_suggestions' ),
						array(
							'id'             => $id,
							'participant_id' => $participant_id,
							'status'         => 'pending',
							'outline_ids'    => implode( ',', $outline_ids ),
							'created_at'     => Input::now(),
						)
					)
				);
				Security::require_audit( 'talk.outline_suggestion', 'participant', $participant_id );
			}
		);
		return self::own( $participant_id );
	}

	/**
	 * Accept applies the suggested list. Reject leaves the speaker's outlines as they are.
	 *
	 * @return array<string,mixed>
	 */
	public static function review_suggestion( string $id, string $decision ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id       = Input::id( $id, 'suggestionId' );
		$decision = Input::enum( $decision, array( 'accept', 'reject' ), 'decision' );
		Db::transaction(
			static function () use ( $wpdb, $id, $decision ): void {
				$row = self::lock_suggestion( $id );
				if ( 'pending' !== (string) $row['status'] ) {
					throw new Domain_Error( 'That suggestion has already been reviewed.', 409, 'suggestion_not_pending' );
				}
				$participant_id = (string) $row['participant_id'];
				if ( 'accept' === $decision ) {
					$outline_ids = self::stored_id_list( (string) $row['outline_ids'] );
					$active      = array();
					foreach ( self::outline_rows() as $outline ) {
						if ( 1 === (int) $outline['active'] ) {
							$active[ (string) $outline['id'] ] = true;
						}
					}
					foreach ( $outline_ids as $outline_id ) {
						if ( ! isset( $active[ $outline_id ] ) ) {
							throw new Domain_Error( 'A suggested outline is no longer active. Reject it or ask the speaker to choose again.', 409, 'outline_inactive' );
						}
					}
					// The same rule as save_speaker: no outlines for a brother past his last day.
					self::assert_can_link_speaker( self::lock_participant( $participant_id ), $outline_ids );
					self::replace_links(
						Tables::name( 'public_talk_speaker_outlines' ),
						'participant_id',
						$participant_id,
						$outline_ids,
						$active
					);
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'public_talk_outline_suggestions' ),
						array(
							'status'      => 'accept' === $decision ? 'accepted' : 'rejected',
							'reviewed_at' => Input::now(),
							'reviewed_by' => get_current_user_id(),
						),
						array( 'id' => $id )
					),
					'The outline suggestion could not be reviewed.'
				);
				Security::require_audit( 'talk.outline_suggestion_review', 'public_talk_outline_suggestion', $id );
			}
		);
		return array(
			'id'          => $id,
			'decision'    => $decision,
			'suggestions' => self::pending_suggestions(),
		);
	}

	/**
	 * Outline numbers each approved local speaker can give.
	 *
	 * @return array<string,list<int>>
	 */
	public static function outline_numbers_by_participant(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT link.participant_id, outline.outline_number
				 FROM %i link
				 INNER JOIN %i outline ON outline.id = link.outline_id
				 WHERE outline.active = 1
				 ORDER BY link.participant_id, outline.outline_number
				 LIMIT 8001',
				Tables::name( 'public_talk_speaker_outlines' ),
				Tables::name( 'public_talk_outlines' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 8000 ) {
			throw new \RuntimeException( 'Speaker outlines could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['participant_id'] ][] = (int) $row['outline_number'];
		}
		return $out;
	}

	/**
	 * @param mixed $value Untrusted list.
	 * @return list<string>
	 */
	public static function normalize_outline_ids( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'outlineIds must be a list.', 400, 'invalid_outline_ids' );
		}
		if ( count( $value ) > self::MAX_PER_SPEAKER ) {
			throw new Domain_Error( 'Choose at most 80 outlines.', 400, 'too_many_outlines' );
		}
		$ids = array();
		foreach ( $value as $id ) {
			$ids[ Input::id( $id, 'outlineId' ) ] = true;
		}
		$out = array_keys( $ids );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function outline_rows(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY outline_number, id LIMIT 2001',
				Tables::name( 'public_talk_outlines' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Public talk outlines could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function outline_row( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', Tables::name( 'public_talk_outlines' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk outline could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Outline not found.', 404, 'outline_not_found' );
		}
		return $row;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function lock_outline( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talk_outlines' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk outline could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Outline not found.', 404, 'outline_not_found' );
		}
		return $row;
	}

	private static function assert_number_free( int $number, ?string $except_id ): void {
		global $wpdb;
		Db::clear_error();
		$table = Tables::name( 'public_talk_outlines' );
		if ( null === $except_id ) {
			$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE outline_number = %d LIMIT 1', $table, $number ) );
		} else {
			$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE outline_number = %d AND id <> %s LIMIT 1', $table, $number, $except_id ) );
		}
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The outline number could not be checked.' );
		}
		if ( null !== $taken && false !== $taken ) {
			throw new Domain_Error( 'That outline number is already used.', 409, 'outline_number_taken' );
		}
	}

	/**
	 * The talks at our hall that use each outline, newest first and without the cancelled ones. A talk
	 * counts as given up to today, and as planned after it. Only the last one given names its speaker.
	 *
	 * @param list<array<string,mixed>> $outline_rows Rows of the catalogue.
	 * @return array<string,list<array{talkId:string,date:string,given:bool,speakerName:?string}>> By outline id.
	 */
	private static function outline_uses( array $outline_rows ): array {
		global $wpdb;
		if ( array() === $outline_rows ) {
			return array();
		}
		$id_by_number = array();
		foreach ( $outline_rows as $outline ) {
			$id_by_number[ (int) $outline['outline_number'] ] = (string) $outline['id'];
		}
		$known_ids = array_flip( $id_by_number );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.date, t.outline_id, t.talk_number, t.is_local,
					t.speaker_participant_id, t.speaker_name, t.speaker_payload_encrypted,
					speaker.first_name AS linked_speaker_first_name,
					speaker.last_name AS linked_speaker_last_name
				 FROM %i t
				 LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				 WHERE t.status <> 'cancelled'
				   AND (t.outline_id IS NOT NULL OR t.talk_number IS NOT NULL)
				 ORDER BY t.date DESC, t.id DESC
				 LIMIT 10001",
				Tables::name( 'public_talks' ),
				Tables::name( 'participants' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 10000 ) {
			throw new \RuntimeException( 'The talks that used each outline could not be read safely.' );
		}
		$today  = Input::today();
		$uses   = array();
		$latest = array();
		// A talk on a weekend whose meeting an event cancelled was not given, nor
		// one on a weekend on which the circuit overseer spoke.
		$past     = array_filter( $rows, static fn( array $row ): bool => (string) $row['date'] <= $today );
		$not_held = Weekend_Meetings::talks_not_held( $past );
		$visits   = Weekend_Meetings::visits( array_values( array_unique( array_map( 'strval', array_column( $past, 'date' ) ) ) ), true );
		foreach ( $rows as $row ) {
			if ( isset( $not_held[ (string) $row['id'] ] ) ) {
				continue;
			}
			// An older talk, or one typed by hand, has only the number.
			$outline_id = '' !== (string) ( $row['outline_id'] ?? '' )
				? (string) $row['outline_id']
				: ( $id_by_number[ (int) ( $row['talk_number'] ?? 0 ) ] ?? '' );
			if ( ! isset( $known_ids[ $outline_id ] ) ) {
				continue;
			}
			$date  = (string) $row['date'];
			$given = $date <= $today;
			$last  = $given && ! isset( $latest[ $outline_id ] );
			if ( $last ) {
				$latest[ $outline_id ] = true;
			}
			// The circuit overseer's own talk has his name in Special events.
			$visit                 = $visits[ $date ] ?? null;
			$overseer              = null !== $visit && (string) $row['id'] === $visit['talkId'] ? $visit['overseerName'] : null;
			$uses[ $outline_id ][] = array(
				'talkId'      => (string) $row['id'],
				'date'        => $date,
				'given'       => $given,
				'speakerName' => $last ? ( $overseer ?? Public_Talks::speaker_name_from_row( $row ) ) : null,
			);
		}
		return $uses;
	}

	/**
	 * @param array<string,mixed> $row Outline row.
	 * @return array<string,mixed>
	 */
	private static function shape_outline( array $row ): array {
		return array(
			'id'           => (string) $row['id'],
			'number'       => (int) $row['outline_number'],
			'title'        => (string) $row['title'],
			'active'       => 1 === (int) $row['active'],
			'origin'       => (string) $row['origin'],
			'seedNumber'   => null === ( $row['seed_number'] ?? null ) || '' === (string) $row['seed_number'] ? null : (int) $row['seed_number'],
			'titleEdited'  => 1 === (int) ( $row['title_edited'] ?? 0 ),
			'numberEdited' => 1 === (int) ( $row['number_edited'] ?? 0 ),
		);
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function speaker_rows(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.first_name, p.last_name, p.active, p.leave_date, p.is_elder, p.is_ministerial_servant, p.is_approved_public_speaker
				 FROM %i p
				 WHERE p.gender = 'M'
				   AND (p.is_elder = 1 OR p.is_ministerial_servant = 1 OR p.is_approved_public_speaker = 1)
				   AND (
				     (p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s))
				     OR p.is_approved_public_speaker = 1
				     OR EXISTS (SELECT 1 FROM %i link WHERE link.participant_id = p.id)
				   )
				 ORDER BY p.last_name, p.first_name, p.id
				 LIMIT 2001",
				Tables::name( 'participants' ),
				Input::today(),
				Tables::name( 'public_talk_speaker_outlines' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Public speakers could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function speaker_projection( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, active, leave_date, is_elder, is_ministerial_servant, is_approved_public_speaker FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'The public speaker could not be read back.' );
		}
		$links = self::links_for( Tables::name( 'public_talk_speaker_outlines' ), 'participant_id', array( $participant_id ) );
		return self::shape_speaker( $row, $links[ $participant_id ] ?? array() );
	}

	/**
	 * @param array<string,mixed> $row  Participant row.
	 * @param list<string>        $links Outline ids.
	 * @return array<string,mixed>
	 */
	private static function shape_speaker( array $row, array $links ): array {
		return array(
			'id'                 => (string) $row['id'],
			'name'               => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
			// A current publisher: false for one who has left or is inactive and is listed only
			// because an approval or outlines are left to take away.
			'active'             => self::is_current( $row ),
			'elder'              => 1 === (int) $row['is_elder'],
			'ministerialServant' => 1 === (int) $row['is_ministerial_servant'],
			'approved'           => 1 === (int) $row['is_approved_public_speaker'],
			'outlineIds'         => $links,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function lock_participant( string $id ): array {
		$row = self::lock_participant_row( $id );
		Security::require_group( (int) $row['group_id'], 'clm_manage_public_talks' );
		return $row;
	}

	/**
	 * Lock a publisher row without a capability check.
	 *
	 * @return array<string,mixed>
	 */
	private static function lock_participant_row( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'participants' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Publisher not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * @param array<string,mixed> $row      Locked participant.
	 * @param list<string>        $outline_ids Requested links. Empty always allowed.
	 */
	private static function assert_can_link_speaker( array $row, array $outline_ids ): void {
		if ( array() === $outline_ids ) {
			return;
		}
		$appointed = 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'] || 1 === (int) $row['is_approved_public_speaker'];
		if ( 'M' !== (string) $row['gender'] || ! $appointed ) {
			throw new Domain_Error( 'Outlines can be assigned to a brother who is an elder or a ministerial servant.', 400, 'speaker_not_eligible' );
		}
		if ( ! self::is_current( $row ) ) {
			throw new Domain_Error( 'This brother is no longer active in the congregation.', 409, 'participant_inactive' );
		}
	}

	/**
	 * @param array<string,mixed> $row Locked participant.
	 */
	private static function assert_can_approve( array $row, bool $approved ): void {
		if ( ! $approved ) {
			return;
		}
		$appointed = 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'];
		if ( 'M' !== (string) $row['gender'] || ! $appointed || ! self::is_current( $row ) ) {
			throw new Domain_Error( 'Only an active elder or ministerial servant can be approved for public talks.', 400, 'speaker_not_eligible' );
		}
	}

	/**
	 * @param list<string> $owner_ids
	 * @return array<string,list<string>>
	 */
	private static function links_for( string $table, string $owner_column, array $owner_ids ): array {
		global $wpdb;
		if ( array() === $owner_ids ) {
			return array();
		}
		if ( ! in_array( $owner_column, array( 'participant_id', 'visiting_speaker_id' ), true ) ) {
			throw new \LogicException( 'Unknown outline link column.' );
		}
		$in   = implode( ',', array_fill( 0, count( $owner_ids ), '%s' ) );
		$args = array_merge( array( $table ), $owner_ids );
		Db::clear_error();
		if ( 'participant_id' === $owner_column ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is generated %s placeholders.
			$sql = "SELECT participant_id AS owner_id, outline_id FROM %i WHERE participant_id IN ($in) ORDER BY outline_id LIMIT 8001";
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is generated %s placeholders.
			$sql = "SELECT visiting_speaker_id AS owner_id, outline_id FROM %i WHERE visiting_speaker_id IN ($in) ORDER BY outline_id LIMIT 8001";
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is one of the two fixed queries above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 8000 ) {
			throw new \RuntimeException( 'Outline links could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['owner_id'] ][] = (string) $row['outline_id'];
		}
		return $out;
	}

	/**
	 * Active outline ids, plus outlines already linked so a retired one can stay.
	 *
	 * @return array<string,true>
	 */
	private static function linkable_outline_ids( string $owner_id, string $table, string $column ): array {
		$current = self::links_for( $table, $column, array( $owner_id ) );
		$ids     = array();
		foreach ( self::outline_rows() as $row ) {
			if ( 1 === (int) $row['active'] ) {
				$ids[ (string) $row['id'] ] = true;
			}
		}
		foreach ( $current[ $owner_id ] ?? array() as $outline_id ) {
			$ids[ $outline_id ] = true;
		}
		return $ids;
	}

	/**
	 * @param list<string>       $outline_ids
	 * @param array<string,true> $allowed
	 */
	private static function replace_links( string $table, string $owner_column, string $owner_id, array $outline_ids, array $allowed ): void {
		global $wpdb;
		if ( ! in_array( $owner_column, array( 'participant_id', 'visiting_speaker_id' ), true ) ) {
			throw new \LogicException( 'Unknown outline link column.' );
		}
		foreach ( $outline_ids as $outline_id ) {
			if ( ! isset( $allowed[ $outline_id ] ) ) {
				throw new Domain_Error( 'Choose outlines from the catalogue.', 400, 'outline_not_found' );
			}
		}
		Db::clear_error();
		$deleted = $wpdb->delete( $table, array( $owner_column => $owner_id ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Outline links could not be replaced.' );
		}
		foreach ( $outline_ids as $outline_id ) {
			Db::assert_write(
				$wpdb->insert(
					$table,
					array(
						$owner_column => $owner_id,
						'outline_id'  => $outline_id,
					)
				),
				'An outline link could not be saved.'
			);
		}
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function visiting_rows(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY active DESC, name, congregation, id LIMIT 2001',
				Tables::name( 'public_talk_visiting_speakers' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Visiting speakers could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function visiting_row( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', Tables::name( 'public_talk_visiting_speakers' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The visiting speaker could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Visiting speaker not found.', 404, 'visiting_speaker_not_found' );
		}
		return $row;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function lock_visiting( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talk_visiting_speakers' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The visiting speaker could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Visiting speaker not found.', 404, 'visiting_speaker_not_found' );
		}
		return $row;
	}

	/**
	 * @param array<string,mixed> $row   Visiting speaker row.
	 * @param list<string>        $links Outline ids.
	 * @return array<string,mixed>
	 */
	private static function visiting_projection( array $row, array $links ): array {
		return array(
			'id'           => (string) $row['id'],
			'name'         => (string) $row['name'],
			'congregation' => (string) $row['congregation'],
			'contact'      => self::decrypt_contact( $row ),
			'active'       => 1 === (int) $row['active'],
			'outlineIds'   => $links,
		);
	}

	private static function encrypt_contact( string $id, string $contact ): ?string {
		if ( '' === $contact ) {
			return null;
		}
		return Security::encrypt_json( array( 'contact' => $contact ), self::CONTACT_PURPOSE, $id, null );
	}

	/**
	 * @param array<string,mixed> $row Visiting speaker row.
	 */
	private static function decrypt_contact( array $row ): string {
		if ( empty( $row['contact_encrypted'] ) ) {
			return '';
		}
		try {
			$payload = Security::decrypt_json( (string) $row['contact_encrypted'], self::CONTACT_PURPOSE, (string) $row['id'], null );
		} catch ( \Throwable ) {
			Security::audit( 'talk.visiting_contact_unreadable', 'public_talk_visiting_speaker', (string) $row['id'], null, 'failure' );
			return '';
		}
		return (string) ( $payload['contact'] ?? '' );
	}

	private static function assert_own_speaker( string $participant_id ): string {
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! self::suggestions_enabled() ) {
			throw new Domain_Error( 'Outline suggestions are turned off.', 403, 'outline_suggestions_disabled' );
		}
		if ( ! self::is_approved( $participant_id ) ) {
			throw new Domain_Error( 'Only approved public speakers can choose outlines.', 403, 'not_approved_public_speaker' );
		}
		return $participant_id;
	}

	/**
	 * @return list<string>|null
	 */
	private static function pending_ids_for( string $participant_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT outline_ids FROM %i WHERE participant_id = %s AND status = 'pending' ORDER BY created_at DESC LIMIT 1",
				Tables::name( 'public_talk_outline_suggestions' ),
				$participant_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Outline suggestions could not be read.' );
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		return self::stored_id_list( $value );
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function pending_suggestions(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT suggestion.id, suggestion.participant_id, suggestion.outline_ids, suggestion.created_at,
					participant.first_name, participant.last_name
				 FROM %i suggestion
				 INNER JOIN %i participant ON participant.id = suggestion.participant_id
				 WHERE suggestion.status = 'pending'
				   AND participant.active = 1 AND (participant.leave_date IS NULL OR participant.leave_date >= %s)
				 ORDER BY suggestion.created_at, suggestion.id
				 LIMIT 501",
				Tables::name( 'public_talk_outline_suggestions' ),
				Tables::name( 'participants' ),
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 500 ) {
			throw new \RuntimeException( 'Outline suggestions could not be read safely.' );
		}
		$ids   = array_map( static fn( array $row ): string => (string) $row['participant_id'], $rows );
		$links = self::links_for( Tables::name( 'public_talk_speaker_outlines' ), 'participant_id', $ids );
		$out   = array();
		foreach ( $rows as $row ) {
			$participant_id = (string) $row['participant_id'];
			$out[]          = array(
				'id'                => (string) $row['id'],
				'participantId'     => $participant_id,
				'name'              => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'outlineIds'        => self::stored_id_list( (string) $row['outline_ids'] ),
				'currentOutlineIds' => $links[ $participant_id ] ?? array(),
				'createdAt'         => (string) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function lock_suggestion( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talk_outline_suggestions' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The outline suggestion could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Outline suggestion not found.', 404, 'suggestion_not_found' );
		}
		return $row;
	}

	/**
	 * @return list<string>
	 */
	private static function stored_id_list( string $stored ): array {
		if ( '' === $stored ) {
			return array();
		}
		$ids = array();
		foreach ( explode( ',', $stored ) as $part ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $part ) ) {
				$ids[ $part ] = true;
			}
		}
		$out = array_keys( $ids );
		sort( $out, SORT_STRING );
		return $out;
	}
}

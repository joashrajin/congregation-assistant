<?php
/**
 * Browser CSV preview-and-commit importer for publishers and service groups.
 *
 * Parses UTF-8 CSV data strictly in memory (never writing uploaded CSV content
 * to disk or database), validates every row against Participants rules, detects
 * duplicates and group-scope violations, verifies preview-to-commit integrity
 * via SHA-256, encrypts private S-21 fields, and records a mandatory audit log.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Generic.Commenting,Squiz.Commenting -- Signatures name the parameters; the class docblock describes the behaviour.

/** Parse, validate, preview, and commit a participant CSV roster. */
final class Participant_Import {
	/** Canonical CSV columns supported for template download and import. */
	public const COLUMNS = array(
		'first_name',
		'last_name',
		'gender',
		'group_label',
		'active',
		'is_baptized',
		'is_elder',
		'is_ministerial_servant',
		'pioneer_status',
		'is_continuous_auxiliary',
		'is_approved_prayer',
		'is_approved_chairman',
		'is_approved_sunday_chairman',
		'is_approved_treasures',
		'is_approved_gems',
		'is_approved_reader',
		'is_approved_watchtower_reader',
		'is_approved_bible_reading',
		'is_approved_conversation',
		'is_approved_follow_up',
		'is_approved_what_would_you_say',
		'is_approved_counselor',
		'is_approved_talk',
		'is_approved_explaining_beliefs',
		'is_approved_making_disciples',
		'is_approved_local_needs',
		'is_approved_cbs',
		'is_approved_public_speaker',
		'is_approved_hall_attendant',
		'is_approved_parking_attendant',
		'is_approved_sound_control',
		'is_approved_platform',
		'is_approved_roving_mic',
		'is_excluded_from_meeting_parts',
		'join_date',
		'leave_date',
		'date_of_birth',
		'baptism_date',
		'hope',
		'notes',
	);

	/** Columns that must appear in every uploaded CSV header. */
	private const REQUIRED_COLUMNS = array(
		'first_name',
		'last_name',
		'gender',
		'group_label',
	);

	/** Additional optional columns mapped directly to Participants fields. */
	private const EXTRA_OPTIONAL_COLUMNS = array(
		'is_deaf',
		'is_blind',
		'is_incarcerated',
		'is_cleaning_coordinator',
		'is_territory_servant',
	);

	/** CSV boolean columns mapped to Participants API keys and default values. */
	private const BOOLEAN_COLUMN_MAP = array(
		'active'                         => array( 'active', true ),
		'is_baptized'                    => array( 'isBaptized', true ),
		'is_elder'                       => array( 'isElder', false ),
		'is_ministerial_servant'         => array( 'isMinisterialServant', false ),
		'is_continuous_auxiliary'        => array( 'isContinuousAuxiliary', false ),
		'is_approved_prayer'             => array( 'isApprovedPrayer', false ),
		'is_approved_chairman'           => array( 'isApprovedChairman', false ),
		'is_approved_sunday_chairman'    => array( 'isApprovedSundayChairman', false ),
		'is_approved_treasures'          => array( 'isApprovedTreasures', false ),
		'is_approved_gems'               => array( 'isApprovedGems', false ),
		'is_approved_reader'             => array( 'isApprovedReader', false ),
		'is_approved_watchtower_reader'  => array( 'isApprovedWatchtowerReader', false ),
		'is_approved_bible_reading'      => array( 'isApprovedBibleReading', false ),
		'is_approved_conversation'       => array( 'isApprovedConversation', false ),
		'is_approved_follow_up'          => array( 'isApprovedFollowUp', false ),
		'is_approved_what_would_you_say' => array( 'isApprovedWhatWouldYouSay', false ),
		'is_approved_counselor'          => array( 'isApprovedCounselor', false ),
		'is_approved_talk'               => array( 'isApprovedTalk', false ),
		'is_approved_explaining_beliefs' => array( 'isApprovedExplainingBeliefs', false ),
		'is_approved_making_disciples'   => array( 'isApprovedMakingDisciples', false ),
		'is_approved_local_needs'        => array( 'isApprovedLocalNeeds', false ),
		'is_approved_cbs'                => array( 'isApprovedCBS', false ),
		'is_approved_public_speaker'     => array( 'isApprovedPublicSpeaker', false ),
		'is_approved_hall_attendant'     => array( 'isApprovedHallAttendant', false ),
		'is_approved_parking_attendant'  => array( 'isApprovedParkingAttendant', false ),
		'is_approved_sound_control'      => array( 'isApprovedSoundControl', false ),
		'is_approved_platform'           => array( 'isApprovedPlatform', false ),
		'is_approved_roving_mic'         => array( 'isApprovedRovingMic', false ),
		'is_excluded_from_meeting_parts' => array( 'isExcludedFromMeetingParts', false ),
		'is_deaf'                        => array( 'isDeaf', false ),
		'is_blind'                       => array( 'isBlind', false ),
		'is_incarcerated'                => array( 'isIncarcerated', false ),
		'is_cleaning_coordinator'        => array( 'isCleaningCoordinator', false ),
		'is_territory_servant'           => array( 'isTerritoryServant', false ),
	);

	private const INSERT_CHUNK_SIZE = 100;

	/**
	 * Preview or commit a participant CSV import.
	 *
	 * @param array<string,mixed> $input csv, mode, conflictPolicy, createMissingGroups, expectedSha256.
	 * @return array<string,mixed>
	 */
	public static function handle( array $input ): array {
		Security::require_cap( 'clm_manage_group_members' );
		Security::require_browser_session();

		$mode                  = Input::enum( $input['mode'] ?? 'preview', array( 'preview', 'commit' ), 'mode' );
		$policy                = Input::enum( $input['conflictPolicy'] ?? 'reject', array( 'reject', 'skip' ), 'conflictPolicy' );
		$create_missing_groups = array_key_exists( 'createMissingGroups', $input )
			? Input::boolean( $input['createMissingGroups'], 'createMissingGroups' )
			: false;
		$can_manage_access     = Security::can( 'clm_manage_access' );
		if ( $create_missing_groups && ! $can_manage_access ) {
			throw new Domain_Error(
				'Creating missing service groups requires congregation access management permission.',
				403,
				'forbidden'
			);
		}

		$expected_hash = strtolower( trim( (string) ( $input['expectedSha256'] ?? '' ) ) );
		if ( 'commit' === $mode && 1 !== preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
			throw new Domain_Error( 'Commit requires the SHA-256 returned by preview.', 400, 'preview_required' );
		}
		if ( 'preview' === $mode && '' !== $expected_hash ) {
			throw new Domain_Error( 'expectedSha256 is used only for commit.', 400, 'invalid_request' );
		}

		$raw_csv = is_string( $input['csv'] ?? null ) ? $input['csv'] : '';
		$sha256  = hash( 'sha256', $raw_csv );
		if ( 'commit' === $mode && ! hash_equals( $expected_hash, $sha256 ) ) {
			throw new Domain_Error( 'The submitted CSV does not match the preview.', 409, 'file_changed' );
		}

		$parsed         = self::parse( $raw_csv );
		$annotated      = self::annotate( $parsed, self::directory( $can_manage_access ), $create_missing_groups );
		$rows           = $annotated['rows'];
		$missing_groups = $annotated['missingGroups'];
		$ready          = array_values( array_filter( $rows, static fn( array $row ): bool => 'ready' === $row['status'] ) );
		$blocked        = count( $rows ) - count( $ready );

		if ( 'preview' === $mode ) {
			return array(
				'mode'                => 'preview',
				'sha256'              => $sha256,
				'conflictPolicy'      => $policy,
				'createMissingGroups' => $create_missing_groups,
				'ready'               => count( $ready ),
				'blocked'             => $blocked,
				'missingGroups'       => $missing_groups,
				'rows'                => self::public_rows( $rows ),
			);
		}

		self::require_importable( $rows, $policy );

		// Pre-generate UUIDs and encrypt existing-group private payloads outside
		// advisory locks so lock hold time is limited to the minimal DB write phase.
		$now                 = Input::now();
		$prepared_writes     = array();
		$needs_cleaning_cap  = false;
		$needs_territory_cap = false;
		foreach ( $rows as $row_index => $row ) {
			if ( 'ready' !== $row['status'] ) {
				continue;
			}
			$prepared = is_array( $row['prepared'] ?? null )
				? $row['prepared']
				: Participants::prepare_import_record( is_array( $row['payload'] ?? null ) ? $row['payload'] : array() );
			$id       = Input::uuid();
			$data     = $prepared['data'];
			$private  = $prepared['private'];

			$data['id']           = $id;
			$data['notes']        = null;
			$data['away_periods'] = null;
			$data['created_at']   = $now;
			$data['updated_at']   = $now;

			if ( 1 === (int) ( $data['is_cleaning_coordinator'] ?? 0 ) ) {
				$needs_cleaning_cap = true;
			}
			if ( 1 === (int) ( $data['is_territory_servant'] ?? 0 ) ) {
				$needs_territory_cap = true;
			}

			$existing_group_id = is_int( $row['groupId'] ?? null ) && (int) $row['groupId'] > 0
				? (int) $row['groupId']
				: null;
			if ( null !== $existing_group_id ) {
				$data['group_id']                  = $existing_group_id;
				$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'participant.private', $id, $existing_group_id );
			}

			$prepared_writes[] = array(
				'rowIndex' => $row_index,
				'id'       => $id,
				'groupId'  => $existing_group_id,
				'groupKey' => (string) ( $row['groupKey'] ?? '' ),
				'data'     => $data,
				'private'  => $private,
			);
		}

		$saved          = 0;
		$created_groups = 0;
		$skipped        = 0;

		// Preserve canonical lock order: Access provisioning lock -> Support_Digest_Lock -> Db::transaction.
		Access::with_provisioning_lock(
			static function () use (
				&$rows,
				&$missing_groups,
				$parsed,
				$policy,
				$sha256,
				$create_missing_groups,
				$prepared_writes,
				$needs_cleaning_cap,
				$needs_territory_cap,
				&$saved,
				&$created_groups,
				&$skipped
			): void {
				Security::require_fresh_cap( 'clm_manage_group_members' );
				if ( $create_missing_groups && ! Security::can( 'clm_manage_access' ) ) {
					throw new Domain_Error(
						'Creating missing service groups requires congregation access management permission.',
						403,
						'forbidden'
					);
				}
				if ( $needs_cleaning_cap && ! Security::can( Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
					throw new Domain_Error(
						'Only the Coordinator can choose cleaning coordinators.',
						403,
						'forbidden'
					);
				}
				if ( $needs_territory_cap && ! Territory_Servants::current_user_can_choose() ) {
					throw new Domain_Error(
						'Only the Coordinator or Service Overseer can choose territory servants.',
						403,
						'forbidden'
					);
				}

				// Another import may have saved the same names or groups while this one
				// waited for the lock, so check them again now that no other can.
				$current        = self::annotate( $parsed, self::directory( Security::can( 'clm_manage_access' ) ), $create_missing_groups );
				$missing_groups = $current['missingGroups'];
				foreach ( $current['rows'] as $row_index => $row ) {
					// A row that was not ready before the lock was not prepared, so it stays as it was.
					if ( 'ready' === $rows[ $row_index ]['status'] ) {
						$rows[ $row_index ] = $row;
					}
				}
				self::require_importable( $rows, $policy );

				$needed_missing_groups = array();
				foreach ( $rows as $row ) {
					if ( 'ready' === $row['status'] && true === ( $row['createGroup'] ?? false ) ) {
						$group_key = (string) ( $row['groupKey'] ?? '' );
						if ( '' !== $group_key && ! isset( $needed_missing_groups[ $group_key ] ) ) {
							$needed_missing_groups[ $group_key ] = (string) $row['groupLabel'];
						}
					}
				}

				Support_Digest_Lock::with(
					static function () use (
						&$rows,
						$policy,
						$sha256,
						$needed_missing_groups,
						$prepared_writes,
						&$saved,
						&$created_groups,
						&$skipped
					): void {
						Db::transaction(
							static function () use (
								&$rows,
								$policy,
								$sha256,
								$needed_missing_groups,
								$prepared_writes,
								&$saved,
								&$created_groups,
								&$skipped
							): void {
								$created_group_ids = array();
								foreach ( $needed_missing_groups as $group_key => $group_label ) {
									$created  = Groups::create(
										array(
											'label'  => $group_label,
											'active' => true,
										)
									);
									$group_id = (int) $created['id'];
									// Only congregation-wide accounts are given a new group. Without
									// it nobody could be added, so nothing is created at all.
									Security::require_group( $group_id, 'clm_manage_group_members' );
									$created_group_ids[ $group_key ] = $group_id;
									++$created_groups;
								}

								$writable           = array();
								$target_group_lines = array();
								foreach ( $prepared_writes as $item ) {
									$row = $rows[ $item['rowIndex'] ];
									if ( 'ready' !== $row['status'] ) {
										continue;
									}
									$group_id = is_int( $row['groupId'] ?? null )
										? $row['groupId']
										: (int) ( $created_group_ids[ $item['groupKey'] ] ?? 0 );
									if ( $group_id <= 0 ) {
										$error = new Domain_Error( 'The target service group could not be resolved.', 409, 'group_inactive' );
										if ( 'reject' === $policy ) {
											// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
											throw new Domain_Error( 'Line ' . (int) $row['line'] . ': ' . $error->getMessage(), $error->status(), $error->error_code() );
										}
										$rows[ $item['rowIndex'] ]['errors'][] = $error->getMessage();
										$rows[ $item['rowIndex'] ]['status']   = 'error';
										continue;
									}
									// The private details are bound to the group: encrypt them
									// here for a group that was not known before the lock.
									if ( $group_id !== $item['groupId'] ) {
										$item['groupId']                           = $group_id;
										$item['data']['group_id']                  = $group_id;
										$item['data']['private_payload_encrypted'] = Security::encrypt_json( $item['private'], 'participant.private', $item['id'], $group_id );
									}
									if ( ! isset( $target_group_lines[ $group_id ] ) ) {
										$target_group_lines[ $group_id ] = (int) $rows[ $item['rowIndex'] ]['line'];
									}
									$writable[] = $item;
								}

								$distinct_group_ids = array_keys( $target_group_lines );
								sort( $distinct_group_ids, SORT_NUMERIC );
								$failed_groups = array();
								foreach ( $distinct_group_ids as $group_id ) {
									$group_id = (int) $group_id;
									try {
										Security::lock_active_group_for_write( $group_id, 'clm_manage_group_members' );
									} catch ( Domain_Error $error ) {
										if ( 'reject' === $policy ) {
											// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
											throw new Domain_Error( 'Line ' . $target_group_lines[ $group_id ] . ': ' . $error->getMessage(), $error->status(), $error->error_code() );
										}
										$failed_groups[ $group_id ] = $error->getMessage();
									}
								}

								if ( array() !== $failed_groups ) {
									$filtered = array();
									foreach ( $writable as $item ) {
										$gid = (int) $item['groupId'];
										if ( isset( $failed_groups[ $gid ] ) ) {
											$rows[ $item['rowIndex'] ]['errors'][] = $failed_groups[ $gid ];
											$rows[ $item['rowIndex'] ]['status']   = 'error';
											continue;
										}
										$filtered[] = $item;
									}
									$writable = $filtered;
								}

								$events = array();
								foreach ( self::insert_chunks( $writable ) as $chunk ) {
									try {
										self::insert_chunk( $chunk );
									} catch ( Domain_Error | Database_Write_Failed $error ) {
										// WordPress refuses, before sending it, a name the column's character set cannot hold.
										if ( $error instanceof Database_Write_Failed && 'wpdb_refused' !== $error->category() ) {
											throw $error;
										}

										// Find the refused row: insert the failing chunk again row by row, in savepoints.
										foreach ( $chunk as $item ) {
											try {
												Db::transaction(
													static function () use ( $item ): void {
														self::insert_single_row( $item );
														if ( 1 === (int) ( $item['data']['is_territory_servant'] ?? 0 ) ) {
															Participants::record_imported_territory_servant( $item['id'], (int) $item['groupId'] );
														}
													}
												);
											} catch ( Domain_Error | Database_Write_Failed $row_error ) {
												if ( $row_error instanceof Database_Write_Failed ) {
													if ( 'wpdb_refused' !== $row_error->category() ) {
														throw $row_error;
													}
													$row_error = new Domain_Error( 'The database cannot store a character in this name.', 400, 'import_unsupported_text' );
												}
												if ( 'reject' === $policy ) {
													// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
													throw new Domain_Error( 'Line ' . (int) $rows[ $item['rowIndex'] ]['line'] . ': ' . $row_error->getMessage(), $row_error->status(), $row_error->error_code() );
												}
												$rows[ $item['rowIndex'] ]['errors'][] = $row_error->getMessage();
												$rows[ $item['rowIndex'] ]['status']   = 'error';
												continue;
											}
											$events[] = array(
												'action'   => 'participant.create',
												'object_type' => 'participant',
												'object_id' => $item['id'],
												'group_id' => (int) $item['groupId'],
											);
											++$saved;
										}
										continue;
									}

									foreach ( $chunk as $item ) {
										if ( 1 === (int) ( $item['data']['is_territory_servant'] ?? 0 ) ) {
											Participants::record_imported_territory_servant( $item['id'], (int) $item['groupId'] );
										}
										$events[] = array(
											'action'      => 'participant.create',
											'object_type' => 'participant',
											'object_id'   => $item['id'],
											'group_id'    => (int) $item['groupId'],
										);
										++$saved;
									}
								}

								if ( 0 === $saved ) {
									// Rolls back any group created for rows that then failed.
									throw new Domain_Error( 'No row could be imported.', 400, 'import_empty' );
								}

								// Inside the transaction: nothing is imported without its audit trail.
								$skipped = count( $rows ) - $saved;
								Security::require_audit_batch( $events );
								Security::require_audit(
									'participant.import',
									'participant',
									$sha256,
									null,
									'success',
									array(
										'saved'       => $saved,
										'group_count' => $created_groups,
										'skipped'     => $skipped,
									)
								);
							}
						);
					}
				);
			}
		);

		return array(
			'mode'                => 'commit',
			'sha256'              => $sha256,
			'conflictPolicy'      => $policy,
			'createMissingGroups' => $create_missing_groups,
			'saved'               => $saved,
			'createdGroups'       => $created_groups,
			'skipped'             => $skipped,
			'blocked'             => $skipped,
			'missingGroups'       => $missing_groups,
			'rows'                => self::public_rows( $rows ),
		);
	}

	/**
	 * Refuse a commit with a row that is not ready in reject mode, or with no ready row.
	 *
	 * @param list<array<string,mixed>> $rows   Annotated rows.
	 * @param string                    $policy reject or skip.
	 * @throws Domain_Error When the rows cannot be imported.
	 */
	private static function require_importable( array $rows, string $policy ): void {
		$ready = count( array_filter( $rows, static fn( array $row ): bool => 'ready' === $row['status'] ) );
		if ( $ready < count( $rows ) && 'reject' === $policy ) {
			throw new Domain_Error( 'Fix the rows that are not ready, or choose skip, before importing.', 409, 'import_blocked' );
		}
		if ( 0 === $ready ) {
			throw new Domain_Error( 'There is no ready row to import.', 400, 'import_empty' );
		}
	}

	/**
	 * Parse and validate CSV rows in memory without touching the database.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function parse( string $csv ): array {
		$table           = Csv_Import::read_table( $csv, true );
		$allowed_columns = array_merge( self::COLUMNS, self::EXTRA_OPTIONAL_COLUMNS );
		$header          = $table['header'];
		if ( count( $header ) !== count( array_unique( $header ) ) ) {
			throw new Domain_Error( 'The CSV header contains duplicate column names.', 400, 'import_header' );
		}
		$unknown = array_values( array_diff( $header, $allowed_columns ) );
		if ( array() !== $unknown ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
			throw new Domain_Error( 'Unknown CSV column: ' . $unknown[0] . '.', 400, 'import_header' );
		}
		$missing_required = array_values( array_diff( self::REQUIRED_COLUMNS, $header ) );
		if ( array() !== $missing_required ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
			throw new Domain_Error( 'The CSV header must include: ' . implode( ', ', self::REQUIRED_COLUMNS ) . '.', 400, 'import_header' );
		}

		$rows = array();
		foreach ( $table['rows'] as $record ) {
			$cells = $record['cells'];
			$row   = array(
				'line'        => $record['line'],
				'firstName'   => '',
				'lastName'    => '',
				'groupLabel'  => '',
				'groupKey'    => '',
				'groupId'     => null,
				'createGroup' => false,
				'payload'     => array(),
				'prepared'    => null,
				'errors'      => array(),
				'status'      => 'ready',
			);
			if ( count( $cells ) !== count( $header ) ) {
				$row['errors'][] = 'This row does not have the header columns.';
				$row['status']   = 'error';
				$rows[]          = $row;
				continue;
			}
			$raw_map = array();
			foreach ( $header as $position => $column ) {
				$raw_map[ $column ] = (string) ( $cells[ $position ] ?? '' );
			}
			self::validate_row( $row, $raw_map );
			$rows[] = $row;
		}
		self::mark_duplicate_names( $rows );
		return $rows;
	}

	/**
	 * Resolve groups, enforce scope/permissions, and detect existing duplicates.
	 *
	 * @param list<array<string,mixed>> $rows                  Parsed rows.
	 * @param array<string,mixed>       $directory             Groups, authorized groups, existing active names, access cap.
	 * @param bool                      $create_missing_groups Whether to allow creating missing groups.
	 * @return array{rows:list<array<string,mixed>>,missingGroups:list<string>}
	 */
	public static function annotate( array $rows, array $directory, bool $create_missing_groups = false ): array {
		$groups            = is_array( $directory['groups'] ?? null ) ? $directory['groups'] : array();
		$authorized_ids    = is_array( $directory['authorizedGroupIds'] ?? null ) ? $directory['authorizedGroupIds'] : array();
		$authorized_lookup = array();
		foreach ( $authorized_ids as $authorized_id ) {
			$authorized_lookup[ (int) $authorized_id ] = true;
		}
		$existing_names    = is_array( $directory['existingNames'] ?? null ) ? $directory['existingNames'] : array();
		$can_manage_access = true === ( $directory['canManageAccess'] ?? false );
		$missing_groups    = array();

		foreach ( $rows as &$row ) {
			$group_label = (string) ( $row['groupLabel'] ?? '' );
			$group_key   = (string) ( $row['groupKey'] ?? '' );
			$hard_errors = 'error' === ( $row['status'] ?? '' ) ? $row['errors'] : array();
			$conflicts   = 'conflict' === ( $row['status'] ?? '' ) ? $row['errors'] : array();

			if ( '' !== $group_key ) {
				$matched_group = $groups[ $group_key ] ?? null;
				if ( is_array( $matched_group ) && true === ( $matched_group['inactive'] ?? false ) ) {
					$hard_errors[] = 'Service group "' . $group_label . '" is inactive. Reactivate it on the Groups screen or choose another group.';
				} elseif ( is_array( $matched_group ) && true === ( $matched_group['ambiguous'] ?? false ) ) {
					$hard_errors[] = 'More than one service group is called "' . $group_label . '". Rename one on the Groups screen first.';
				} elseif ( is_array( $matched_group ) ) {
					$group_id = (int) $matched_group['id'];
					if ( isset( $authorized_lookup[ $group_id ] ) ) {
						$row['groupId']     = $group_id;
						$row['groupLabel']  = (string) $matched_group['label'];
						$row['createGroup'] = false;
					} else {
						$hard_errors[] = 'You do not have permission to import publishers into group "' . $group_label . '".';
					}
				} else {
					if ( ! isset( $missing_groups[ $group_key ] ) ) {
						$missing_groups[ $group_key ] = $group_label;
					}
					if ( $create_missing_groups && $can_manage_access ) {
						$row['groupId']     = null;
						$row['createGroup'] = true;
					} elseif ( $can_manage_access ) {
						$hard_errors[] = 'Service group "' . $group_label . '" does not exist. Enable "Create missing service groups" to create it.';
					} else {
						$hard_errors[] = 'Service group "' . $group_label . '" does not exist and requires access management permission (clm_manage_access) to create.';
					}
				}
			}

			$full_name = trim( (string) ( $row['firstName'] ?? '' ) . ' ' . (string) ( $row['lastName'] ?? '' ) );
			$name_key  = '' !== $full_name ? self::name_key( $full_name ) : '';
			if ( '' !== $name_key && isset( $existing_names[ $name_key ] ) ) {
				$conflicts[] = 'An active publisher named "' . $full_name . '" already exists.';
			}

			$row['errors'] = array_values( array_unique( array_merge( $hard_errors, $conflicts ) ) );
			if ( array() !== $hard_errors ) {
				$row['status'] = 'error';
			} elseif ( array() !== $conflicts ) {
				$row['status'] = 'conflict';
			} else {
				$row['status'] = 'ready';
			}
		}
		unset( $row );

		return array(
			'rows'          => $rows,
			'missingGroups' => array_values( $missing_groups ),
		);
	}

	/**
	 * Validate a single parsed row against formula-injection rules and Participants::prepare_import_record.
	 *
	 * @param array<string,mixed>  $row     Output row being built.
	 * @param array<string,string> $raw_map Column name => raw cell value.
	 */
	private static function validate_row( array &$row, array $raw_map ): void {
		$errors = array();
		foreach ( $raw_map as $column => $raw_value ) {
			if ( self::has_formula_prefix( $raw_value ) ) {
				$errors[] = $column . ' cannot start with a spreadsheet formula character (=, +, -, or @).';
			}
		}

		$first_name  = trim( (string) ( $raw_map['first_name'] ?? '' ) );
		$last_name   = trim( (string) ( $raw_map['last_name'] ?? '' ) );
		$group_label = trim( (string) ( $raw_map['group_label'] ?? '' ) );

		$row['firstName']  = $first_name;
		$row['lastName']   = $last_name;
		$row['groupLabel'] = $group_label;

		if ( '' === $group_label ) {
			$errors[] = 'group_label is required.';
		} else {
			try {
				$clean_group       = Input::text( $group_label, 120, 'group_label', true );
				$row['groupLabel'] = $clean_group;
				$row['groupKey']   = self::name_key( $clean_group );
			} catch ( Domain_Error $error ) {
				$errors[] = $error->getMessage();
			}
		}

		$payload = array(
			'firstName' => $first_name,
			'lastName'  => $last_name,
			'gender'    => strtoupper( trim( (string) ( $raw_map['gender'] ?? '' ) ) ),
		);

		// The Add participant form always sends "active", which is what refuses an
		// active publisher with a past leave date. Send it here too when the column is absent.
		$payload['active'] = true;

		foreach ( self::BOOLEAN_COLUMN_MAP as $column => [$api_key, $default] ) {
			if ( ! array_key_exists( $column, $raw_map ) ) {
				continue;
			}
			$parsed_bool = self::parse_boolean_cell( $raw_map[ $column ], $default, $column );
			if ( null !== $parsed_bool['error'] ) {
				$errors[] = $parsed_bool['error'];
			} else {
				$payload[ $api_key ] = $parsed_bool['value'];
			}
		}

		if ( array_key_exists( 'pioneer_status', $raw_map ) ) {
			$pioneer                  = strtolower( trim( $raw_map['pioneer_status'] ) );
			$payload['pioneerStatus'] = '' === $pioneer ? 'none' : $pioneer;
		}
		if ( array_key_exists( 'join_date', $raw_map ) ) {
			$payload['joinDate'] = trim( $raw_map['join_date'] );
		}
		if ( array_key_exists( 'leave_date', $raw_map ) ) {
			$payload['leaveDate'] = trim( $raw_map['leave_date'] );
		}
		if ( array_key_exists( 'date_of_birth', $raw_map ) ) {
			$payload['dateOfBirth'] = trim( $raw_map['date_of_birth'] );
		}
		if ( array_key_exists( 'baptism_date', $raw_map ) ) {
			$payload['baptismDate'] = trim( $raw_map['baptism_date'] );
		}
		if ( array_key_exists( 'hope', $raw_map ) ) {
			$hope            = strtolower( trim( $raw_map['hope'] ) );
			$payload['hope'] = '' === $hope ? null : $hope;
		}
		if ( array_key_exists( 'notes', $raw_map ) ) {
			$payload['notes'] = trim( $raw_map['notes'] );
		}

		if ( array() === $errors ) {
			try {
				$prepared         = Participants::prepare_import_record( $payload );
				$row['firstName'] = (string) $prepared['data']['first_name'];
				$row['lastName']  = (string) $prepared['data']['last_name'];
				$row['payload']   = $payload;
				$row['prepared']  = $prepared;
			} catch ( Domain_Error $error ) {
				$errors[] = $error->getMessage();
			}
		}

		$row['errors'] = $errors;
		$row['status'] = array() === $errors ? 'ready' : 'error';
	}

	/**
	 * Detect spreadsheet formula prefixes aligned with Exports::spreadsheet_text.
	 */
	private static function has_formula_prefix( string $value ): bool {
		return 1 === preg_match( '/^[\x{FEFF}\p{Z}\s]*[=+\-@]/u', $value );
	}

	/**
	 * Parse a CSV boolean cell (1/0, true/false, yes/no, or blank for default).
	 *
	 * @return array{value:bool,error:?string}
	 */
	private static function parse_boolean_cell( string $raw, bool $fallback, string $column ): array {
		$value = strtolower( trim( $raw ) );
		if ( '' === $value ) {
			return array(
				'value' => $fallback,
				'error' => null,
			);
		}
		if ( in_array( $value, array( '1', 'true', 'yes' ), true ) ) {
			return array(
				'value' => true,
				'error' => null,
			);
		}
		if ( in_array( $value, array( '0', 'false', 'no' ), true ) ) {
			return array(
				'value' => false,
				'error' => null,
			);
		}
		return array(
			'value' => $fallback,
			'error' => $column . ' must be yes/no, true/false, or 1/0.',
		);
	}

	/**
	 * Mark duplicate normalized full names within the uploaded file as conflicts.
	 *
	 * @param list<array<string,mixed>> $rows
	 */
	private static function mark_duplicate_names( array &$rows ): void {
		$seen = array();
		foreach ( $rows as &$row ) {
			if ( 'error' === $row['status'] ) {
				continue;
			}
			$full_name = trim( (string) $row['firstName'] . ' ' . (string) $row['lastName'] );
			if ( '' === $full_name ) {
				continue;
			}
			$key = self::name_key( $full_name );
			if ( isset( $seen[ $key ] ) ) {
				$row['errors'][] = 'The file already contains a publisher named "' . $full_name . '".';
				$row['status']   = 'conflict';
			}
			$seen[ $key ] = true;
		}
		unset( $row );
	}

	private static function name_key( string $name ): string {
		return Csv_Import::name_key( $name, true );
	}

	/**
	 * Load active groups, caller scope, and existing active publisher names.
	 *
	 * @return array<string,mixed>
	 */
	private static function directory( bool $can_manage_access ): array {
		global $wpdb;

		$authorized_groups = Security::current_user_groups();
		$authorized_lookup = array();
		foreach ( $authorized_groups as $group_id ) {
			if ( Security::can_group( $group_id, 'clm_manage_group_members' ) ) {
				$authorized_lookup[ $group_id ] = true;
			}
		}
		$authorized_ids = array_map( 'intval', array_keys( $authorized_lookup ) );

		Db::clear_error();
		$group_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label, active FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY active DESC, display_order ASC, id ASC LIMIT 501',
				Tables::name( 'groups' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $group_rows ) || count( $group_rows ) > 500 ) {
			throw new \RuntimeException( 'Service groups could not be read for the import.' );
		}
		$groups = array();
		foreach ( $group_rows as $group_row ) {
			$label_key = self::name_key( (string) $group_row['label'] );
			$active    = 1 === (int) $group_row['active'];
			if ( ! isset( $groups[ $label_key ] ) ) {
				$groups[ $label_key ] = array(
					'id'        => (int) $group_row['id'],
					'label'     => (string) $group_row['label'],
					'inactive'  => ! $active,
					'ambiguous' => false,
				);
			} elseif ( $active ) {
				// Active rows are read first, so this is a second active group with the same name.
				$groups[ $label_key ]['ambiguous'] = true;
			}
		}

		$existing_names = array();
		if ( array() !== $authorized_ids ) {
			$in   = implode( ',', array_fill( 0, count( $authorized_ids ), '%d' ) );
			$args = array_merge( array( Tables::name( 'participants' ) ), $authorized_ids, array( Input::today() ) );
			Db::clear_error();
			$people = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments hold the generated IN-list group IDs and site date.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT first_name, last_name FROM %i WHERE active = 1 AND group_id IN ($in) AND (leave_date IS NULL OR leave_date >= %s) ORDER BY id LIMIT 5001",
					...$args
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $people ) || count( $people ) > 5000 ) {
				throw new \RuntimeException( 'Publishers could not be read for the import.' );
			}
			foreach ( $people as $person ) {
				$key                    = self::name_key( (string) $person['first_name'] . ' ' . (string) $person['last_name'] );
				$existing_names[ $key ] = true;
			}
		}

		return array(
			'groups'             => $groups,
			'authorizedGroupIds' => $authorized_ids,
			'existingNames'      => $existing_names,
			'canManageAccess'    => $can_manage_access,
		);
	}

	/**
	 * Split prepared rows, in file order, into chunks for insert_chunk().
	 *
	 * The table has ascii columns beside its text columns, so WordPress refuses
	 * any raw query on it with a non-ASCII character, such as an accented name.
	 * $wpdb->insert() checks each column instead, so such a row is a chunk of its own.
	 *
	 * @param list<array{rowIndex:int,id:string,groupId:?int,groupKey:string,data:array<string,mixed>,private:array<string,mixed>}> $items Prepared rows.
	 * @return list<non-empty-list<array{rowIndex:int,id:string,groupId:?int,groupKey:string,data:array<string,mixed>,private:array<string,mixed>}>>
	 */
	private static function insert_chunks( array $items ): array {
		$chunks = array();
		$chunk  = array();
		foreach ( $items as $item ) {
			$ascii = 1 !== preg_match( '/[^\x00-\x7F]/', implode( '', $item['data'] ) );
			if ( array() !== $chunk && ( ! $ascii || count( $chunk ) >= self::INSERT_CHUNK_SIZE ) ) {
				$chunks[] = $chunk;
				$chunk    = array();
			}
			if ( $ascii ) {
				$chunk[] = $item;
			} else {
				$chunks[] = array( $item );
			}
		}
		if ( array() !== $chunk ) {
			$chunks[] = $chunk;
		}
		return $chunks;
	}

	/**
	 * Insert one chunk from insert_chunks(), several rows in one prepared query.
	 *
	 * The columns come from the rows, as in $wpdb->insert(), so a column added to
	 * Participants needs no change here. In a row without a column that another
	 * row sets, the column gets its database default.
	 *
	 * @param non-empty-list<array{rowIndex:int,id:string,groupId:?int,groupKey:string,data:array<string,mixed>,private:array<string,mixed>}> $chunk Prepared chunk.
	 */
	private static function insert_chunk( array $chunk ): void {
		global $wpdb;

		if ( 1 === count( $chunk ) ) {
			self::insert_single_row( $chunk[0] );
			return;
		}

		$columns = array_keys( array_merge( ...array_column( $chunk, 'data' ) ) );
		$tuples  = array();
		$args    = array_merge( array( Tables::name( 'participants' ) ), $columns );
		foreach ( $chunk as $item ) {
			$tokens = array();
			foreach ( $columns as $column ) {
				$value = $item['data'][ $column ] ?? null;
				if ( null !== $value ) {
					$tokens[] = is_int( $value ) ? '%d' : '%s';
					$args[]   = $value;
				} else {
					$tokens[] = array_key_exists( $column, $item['data'] ) ? 'NULL' : 'DEFAULT';
				}
			}
			$tuples[] = '(' . implode( ', ', $tokens ) . ')';
		}

		$columns_sql = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		$values_sql  = implode( ', ', $tuples );
		Db::clear_error();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no multi-row insert helper; $columns_sql holds one %i per column and $values_sql only literal NULL or DEFAULT and counted %s/%d tokens matching $args.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i ({$columns_sql}) VALUES {$values_sql}",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		Db::assert_write( true === $result ? count( $chunk ) : $result );
	}

	/**
	 * Insert one prepared participant row.
	 *
	 * @param array{rowIndex:int,id:string,groupId:?int,groupKey:string,data:array<string,mixed>,private:array<string,mixed>} $item Prepared row.
	 */
	private static function insert_single_row( array $item ): void {
		global $wpdb;

		Db::clear_error();
		Db::assert_write( $wpdb->insert( Tables::name( 'participants' ), $item['data'] ) );
	}

	/**
	 * Strip internal payloads (including private S-21 data) before returning REST rows.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private static function public_rows( array $rows ): array {
		return array_map(
			static fn( array $row ): array => array(
				'line'        => (int) $row['line'],
				'firstName'   => (string) ( $row['firstName'] ?? '' ),
				'lastName'    => (string) ( $row['lastName'] ?? '' ),
				'groupLabel'  => (string) ( $row['groupLabel'] ?? '' ),
				'createGroup' => true === ( $row['createGroup'] ?? false ),
				'status'      => (string) ( $row['status'] ?? 'error' ),
				'errors'      => array_values( array_map( 'strval', is_array( $row['errors'] ?? null ) ? $row['errors'] : array() ) ),
			),
			$rows
		);
	}
}

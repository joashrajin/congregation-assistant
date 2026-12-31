<?php
/**
 * CSV backfill for public talks the overseer already planned by hand.
 *
 * Imported rows are manual and locked, so auto-fill will not replace them
 * and clash checks include them. See docs/PUBLIC-TALKS.md for the columns.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Generic.Commenting,Squiz.Commenting -- Signatures name the parameters; the class docblock describes the behaviour.

/** Parse and commit a public-talk CSV. */
final class Public_Talk_Import {
	public const COLUMNS = array(
		'type',
		'date',
		'speaker',
		'congregation',
		'outline_number',
		'custom_title',
		'destination',
		'notes',
		'chairman',
		'reader',
	);

	/**
	 * Read the CSV without writing. Commit writes the rows that are ready.
	 *
	 * @param array<string,mixed> $input csv, mode, conflictPolicy.
	 * @return array<string,mixed>
	 */
	public static function handle( array $input ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$mode    = Input::enum( $input['mode'] ?? 'preview', array( 'preview', 'commit' ), 'mode' );
		$policy  = Input::enum( $input['conflictPolicy'] ?? 'reject', array( 'reject', 'skip' ), 'conflictPolicy' );
		$parsed  = self::parse( (string) ( $input['csv'] ?? '' ) );
		$rows    = self::annotate( $parsed, self::directory() + array( 'conductors' => self::conductors( $parsed ) ) );
		$ready   = array_values( array_filter( $rows, static fn( array $row ): bool => 'ready' === $row['status'] ) );
		$blocked = count( $rows ) - count( $ready );
		if ( 'preview' === $mode ) {
			return array(
				'mode'           => 'preview',
				'conflictPolicy' => $policy,
				'ready'          => count( $ready ),
				'blocked'        => $blocked,
				'rows'           => $rows,
			);
		}
		if ( $blocked > 0 && 'reject' === $policy ) {
			throw new Domain_Error( 'Fix the rows that are not ready, or choose skip, before importing.', 409, 'import_blocked' );
		}
		if ( array() === $ready ) {
			throw new Domain_Error( 'There is no ready row to import.', 400, 'import_empty' );
		}
		$saved = 0;
		// Public_Talks writes take this lock before their transaction; hold it
		// around the whole import so the order is the same.
		// The closures take the rows and the count by reference: an arrow
		// function would copy them, so row errors and the count would be lost.
		Support_Digest_Lock::with(
			static function () use ( &$rows, $policy, &$saved ): void {
				Db::transaction(
					static function () use ( &$rows, $policy, &$saved ): void {
						$created_visiting = array();
						foreach ( $rows as &$row ) {
							if ( 'ready' !== $row['status'] ) {
								continue;
							}
							try {
								// Each row has its own savepoint, so a row the write path
								// refuses is reported on its line instead of undoing the file.
								$created = Db::transaction(
									static fn(): array => self::write_row( $row, $created_visiting )
								);
							} catch ( Domain_Error $error ) {
								if ( 'reject' === $policy ) {
									// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON.
									throw new Domain_Error( 'Line ' . (int) $row['line'] . ': ' . $error->getMessage(), $error->status(), $error->error_code() );
								}
								$row['errors'][] = $error->getMessage();
								$row['status']   = 'error';
								continue;
							}
							$created_visiting += $created;
							++$saved;
						}
						unset( $row );
					}
				);
			}
		);
		Security::require_audit( 'talk.import', 'public_talk', 'csv' );
		return array(
			'mode'           => 'commit',
			'conflictPolicy' => $policy,
			'saved'          => $saved,
			'blocked'        => count( $rows ) - $saved,
			'rows'           => $rows,
		);
	}

	/**
	 * Split a CSV into typed rows. Structural problems are on each row.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function parse( string $csv ): array {
		$table    = Csv_Import::read_table( $csv, false );
		$expected = self::COLUMNS;
		$actual   = $table['header'];
		if ( $actual !== $expected ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are JSON. The header names are a fixed constant.
			throw new Domain_Error( 'The CSV header must be: ' . implode( ',', self::COLUMNS ) . '.', 400, 'import_header' );
		}
		$rows = array();
		foreach ( $table['rows'] as $record ) {
			$cells = $record['cells'];
			$row   = array(
				'line'   => $record['line'],
				'errors' => array(),
				'status' => 'ready',
			);
			if ( count( $cells ) !== count( $expected ) ) {
				$row['errors'][] = 'This row does not have the header columns.';
				$row['status']   = 'error';
				$rows[]          = $row;
				continue;
			}
			foreach ( $expected as $position => $column ) {
				$row[ $column ] = trim( (string) $cells[ $position ] );
			}
			self::validate_shape( $row );
			$rows[] = $row;
		}
		self::mark_duplicate_dates( $rows );
		return $rows;
	}

	/**
	 * Match names and outlines. Does not write.
	 *
	 * Participants are current people only, and roles says which duties each
	 * may take (speaker, chairman, reader). Outlines carry active, and only
	 * active visiting speakers are listed. awayDuties are existing away talks.
	 *
	 * @param list<array<string,mixed>> $rows Parsed rows.
	 * @param array<string,mixed>       $directory Participants, roles, outlines, visiting speakers, taken dates, local and away duties.
	 * @return list<array<string,mixed>>
	 */
	public static function annotate( array $rows, array $directory ): array {
		$taken = array();
		foreach ( $directory['takenDates'] ?? array() as $date ) {
			$taken[ (string) $date ] = true;
		}
		$duties      = $directory['localDuties'] ?? array();
		$away_duties = $directory['awayDuties'] ?? array();
		$roles       = $directory['roles'] ?? array();
		$file_local  = array();
		$file_away   = array();
		foreach ( $rows as &$row ) {
			if ( 'error' === ( $row['status'] ?? '' ) ) {
				continue;
			}
			$errors = $row['errors'];
			$type   = (string) $row['type'];
			$date   = (string) $row['date'];
			if ( in_array( $type, array( 'local', 'visiting' ), true ) && isset( $taken[ $date ] ) ) {
				$errors[] = 'This congregation already has a talk on that date.';
			}
			$outline_number = (string) ( $row['outline_number'] ?? '' );
			if ( '' !== $outline_number ) {
				$outline = $directory['outlines'][ (int) $outline_number ] ?? null;
				if ( ! is_array( $outline ) ) {
					$errors[] = 'That outline number is not in the catalogue.';
				} elseif ( false === ( $outline['active'] ?? true ) ) {
					$errors[] = 'That outline is retired in the catalogue.';
				} else {
					$row['outlineId'] = $outline['id'];
					$row['title']     = $outline['title'];
				}
			} else {
				$row['outlineId'] = null;
				$row['title']     = (string) $row['custom_title'];
			}
			if ( 'visiting' === $type ) {
				$key                      = self::name_key( (string) $row['speaker'] . '|' . (string) $row['congregation'] );
				$match                    = $directory['visiting'][ $key ] ?? null;
				$row['visitingSpeakerId'] = is_string( $match ) ? $match : null;
				$row['createVisiting']    = null === $match;
				if ( null === $match && isset( $directory['inactiveVisiting'][ $key ] ) ) {
					$errors[] = 'That visiting speaker is turned off in the visiting-speaker list.';
				}
			}
			if ( in_array( $type, array( 'local', 'away' ), true ) ) {
				$speaker = self::match_person( (string) $row['speaker'], $directory['participants'] ?? array() );
				if ( null !== $speaker['error'] ) {
					$errors[] = $speaker['error'];
				} elseif ( ! in_array( 'speaker', $roles[ $speaker['id'] ] ?? array(), true ) ) {
					$errors[] = '"' . $row['speaker'] . '" is not an active elder or ministerial servant.';
				} else {
					$row['participantId'] = $speaker['id'];
				}
			}
			foreach ( array(
				'chairman' => 'chairmanParticipantId',
				'reader'   => 'watchtowerReaderParticipantId',
			) as $column => $target ) {
				if ( '' === (string) ( $row[ $column ] ?? '' ) ) {
					continue;
				}
				$match = self::match_person( (string) $row[ $column ], $directory['participants'] ?? array() );
				if ( null !== $match['error'] ) {
					$errors[] = $match['error'];
				} elseif ( ! in_array( $column, $roles[ $match['id'] ] ?? array(), true ) ) {
					$errors[] = '"' . $row[ $column ] . '" is not approved as ' . ( 'chairman' === $column ? 'chairman' : 'Watchtower reader' ) . '.';
				} else {
					$row[ $target ] = $match['id'];
					if ( 'away' !== $type && ( $directory['conductors'][ $date ] ?? null ) === $match['id'] ) {
						$errors[] = '"' . $row[ $column ] . '" already conducts the Watchtower study on that date, so he cannot also be the ' . ( 'chairman' === $column ? 'chairman' : 'Watchtower reader' ) . '.';
					}
				}
			}
			$people = array();
			foreach ( array( 'participantId', 'chairmanParticipantId', 'watchtowerReaderParticipantId' ) as $key ) {
				if ( isset( $row[ $key ] ) ) {
					$people[] = (string) $row[ $key ];
				}
			}
			if ( 'away' === $type && isset( $row['participantId'] ) ) {
				$key = $date . '|' . $row['participantId'];
				if ( isset( $duties[ $key ] ) ) {
					$errors[] = 'This brother already has a local public-talk duty on that date.';
				} elseif ( isset( $file_local[ $key ] ) ) {
					$errors[] = 'This brother already has a local public-talk duty in this file on that date.';
				}
				$file_away[ $key ] = true;
			} elseif ( in_array( $type, array( 'local', 'visiting' ), true ) ) {
				// A visiting talk has no local speaker, but its chairman and
				// Watchtower reader are ours.
				foreach ( $people as $person ) {
					$key = $date . '|' . $person;
					if ( isset( $away_duties[ $key ] ) ) {
						$errors[] = 'A brother on this talk already has an away talk on that date.';
					} elseif ( isset( $file_away[ $key ] ) ) {
						$errors[] = 'A brother on this talk already has an away talk in this file on that date.';
					}
					$file_local[ $key ] = true;
				}
			}
			$row['errors'] = $errors;
			$row['status'] = array() === $errors ? 'ready' : ( self::is_conflict( $errors ) ? 'conflict' : 'error' );
			if ( 'conflict' === $row['status'] && self::has_hard_error( $errors ) ) {
				$row['status'] = 'error';
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * @param array<string,mixed> $row Row being validated.
	 */
	private static function validate_shape( array &$row ): void {
		$type        = strtolower( (string) $row['type'] );
		$row['type'] = $type;
		if ( ! in_array( $type, array( 'local', 'visiting', 'away' ), true ) ) {
			$row['errors'][] = 'type must be local, visiting, or away.';
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $row['date'], new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== (string) $row['date'] ) {
			$row['errors'][] = 'date must be YYYY-MM-DD.';
		}
		if ( '' !== (string) $row['outline_number'] && 1 !== preg_match( '/^[1-9][0-9]{0,2}$/', (string) $row['outline_number'] ) ) {
			$row['errors'][] = 'outline_number must be a catalogue number or blank.';
		}
		if ( '' !== (string) $row['outline_number'] && '' !== (string) $row['custom_title'] ) {
			$row['errors'][] = 'Use an outline number or a custom title, not both.';
		}
		if ( strlen( (string) $row['custom_title'] ) > 200 ) {
			$row['errors'][] = 'custom_title is too long.';
		}
		if ( strlen( (string) $row['notes'] ) > 500 ) {
			$row['errors'][] = 'notes is too long.';
		}
		if ( in_array( $type, array( 'local', 'away' ), true ) && '' === (string) $row['speaker'] ) {
			$row['errors'][] = 'speaker is required.';
		}
		if ( 'visiting' === $type && ( '' === (string) $row['speaker'] || '' === (string) $row['congregation'] ) ) {
			$row['errors'][] = 'A visiting talk needs the speaker and congregation.';
		}
		if ( 'away' === $type && '' === (string) $row['destination'] ) {
			$row['errors'][] = 'destination is required for an away talk.';
		}
		if ( 'away' === $type && ( '' !== (string) $row['chairman'] || '' !== (string) $row['reader'] ) ) {
			$row['errors'][] = 'An away talk has no local chairman or Watchtower reader.';
		}
		if ( strlen( (string) $row['destination'] ) > 120 || strlen( (string) $row['congregation'] ) > 120 || strlen( (string) $row['speaker'] ) > 190 ) {
			$row['errors'][] = 'A name or congregation is too long.';
		}
		if ( array() !== $row['errors'] ) {
			$row['status'] = 'error';
		}
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 */
	private static function mark_duplicate_dates( array &$rows ): void {
		$seen = array();
		foreach ( $rows as &$row ) {
			if ( 'error' === $row['status'] || ! in_array( $row['type'], array( 'local', 'visiting' ), true ) ) {
				continue;
			}
			$date = (string) $row['date'];
			if ( isset( $seen[ $date ] ) ) {
				$row['errors'][] = 'The file already has a local or visiting talk on that date.';
				$row['status']   = 'conflict';
			}
			$seen[ $date ] = true;
		}
		unset( $row );
	}

	/**
	/**
	 *
	 * @param array<string,list<string>|string> $participants Lower-case name to one id, or a list when ambiguous.
	 * @return array{id:?string,error:?string}
	 */
	private static function match_person( string $name, array $participants ): array {
		$key = self::name_key( $name );
		if ( ! isset( $participants[ $key ] ) ) {
			return array(
				'id'    => null,
				'error' => 'No publisher matches "' . $name . '".',
			);
		}
		$match = $participants[ $key ];
		if ( is_array( $match ) ) {
			return array(
				'id'    => null,
				'error' => '"' . $name . '" matches more than one publisher.',
			);
		}
		return array(
			'id'    => $match,
			'error' => null,
		);
	}

	private static function name_key( string $name ): string {
		return Csv_Import::name_key( $name, false );
	}

	/**
	 * @param list<string> $errors
	 */
	private static function is_conflict( array $errors ): bool {
		foreach ( $errors as $error ) {
			if ( str_contains( $error, 'already' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<string> $errors
	 */
	private static function has_hard_error( array $errors ): bool {
		foreach ( $errors as $error ) {
			if ( ! str_contains( $error, 'already' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Who conducts the Watchtower study on the dates of a file, from today on.
	 *
	 * @param list<array<string,mixed>> $rows Parsed rows.
	 * @return array<string,string> Publisher by date.
	 */
	private static function conductors( array $rows ): array {
		$dates = array();
		foreach ( $rows as $row ) {
			if ( 'error' !== $row['status'] && 'away' !== $row['type'] && (string) $row['date'] >= Input::today() ) {
				$dates[] = (string) $row['date'];
			}
		}
		return array_filter( array_map( static fn( array $conductor ): string => (string) $conductor['participantId'], Watchtower_Conductors::for_dates( $dates, false, true ) ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function directory(): array {
		global $wpdb;
		Db::clear_error();
		// Current people only: a leaver or an inactive namesake is never matched.
		$people = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, gender, is_elder, is_ministerial_servant,
					is_approved_sunday_chairman, is_approved_watchtower_reader
				 FROM %i
				 WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s)
				 ORDER BY id LIMIT 5001',
				Tables::name( 'participants' ),
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $people ) || count( $people ) > 5000 ) {
			throw new \RuntimeException( 'Publishers could not be read for the import.' );
		}
		$participants = array();
		$roles        = array();
		foreach ( $people as $person ) {
			$id  = (string) $person['id'];
			$key = self::name_key( (string) $person['first_name'] . ' ' . (string) $person['last_name'] );
			if ( isset( $participants[ $key ] ) ) {
				$participants[ $key ] = array();
			} else {
				$participants[ $key ] = $id;
			}
			$appointed    = 'M' === (string) $person['gender'] && ( 1 === (int) $person['is_elder'] || 1 === (int) $person['is_ministerial_servant'] );
			$roles[ $id ] = array();
			if ( $appointed ) {
				$roles[ $id ][] = 'speaker';
			}
			if ( $appointed && 1 === (int) $person['is_approved_sunday_chairman'] ) {
				$roles[ $id ][] = 'chairman';
			}
			if ( 1 === (int) $person['is_approved_watchtower_reader'] ) {
				$roles[ $id ][] = 'reader';
			}
		}
		$outlines = array();
		foreach ( Public_Talk_Outlines::list_outlines() as $outline ) {
			$outlines[ (int) $outline['number'] ] = array(
				'id'     => (string) $outline['id'],
				'title'  => (string) $outline['title'],
				'active' => true === $outline['active'],
			);
		}
		$visiting          = array();
		$inactive_visiting = array();
		foreach ( Public_Talk_Outlines::bundle()['visitingSpeakers'] as $speaker ) {
			$key = self::name_key( (string) $speaker['name'] . '|' . (string) $speaker['congregation'] );
			if ( true === $speaker['active'] ) {
				$visiting[ $key ] = (string) $speaker['id'];
			} else {
				$inactive_visiting[ $key ] = true;
			}
		}
		$away_duties = array();
		foreach ( Public_Talk_Away::between( '0001-01-01', '9999-12-31' ) as $away ) {
			$away_duties[ (string) $away['date'] . '|' . (string) $away['participantId'] ] = true;
		}
		Db::clear_error();
		$talks = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT talk.date, talk.is_local, talk.speaker_participant_id, talk.chairman_participant_id,
				        talk.watchtower_reader_participant_id, talk.opening_prayer_participant_id,
				        talk.closing_prayer_participant_id, host.participant_id AS host_participant_id
				 FROM %i talk
				 LEFT JOIN %i host ON host.talk_id = talk.id AND talk.is_local = 0
				 WHERE talk.status <> 'cancelled' ORDER BY talk.date LIMIT 2001",
				Tables::name( 'public_talks' ),
				Tables::name( 'public_talk_hosts' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $talks ) || count( $talks ) > 2000 ) {
			throw new \RuntimeException( 'Existing talks could not be read for the import.' );
		}
		$taken  = array();
		$duties = array();
		foreach ( $talks as $talk ) {
			$taken[ (string) $talk['date'] ] = (string) $talk['date'];
			foreach ( array( 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id', 'host_participant_id' ) as $column ) {
				if ( 'speaker_participant_id' === $column && 1 !== (int) $talk['is_local'] ) {
					continue;
				}
				$id = (string) ( $talk[ $column ] ?? '' );
				if ( '' !== $id ) {
					$duties[ (string) $talk['date'] . '|' . $id ] = true;
				}
			}
		}
		return array(
			'participants'     => $participants,
			'roles'            => $roles,
			'outlines'         => $outlines,
			'visiting'         => $visiting,
			'inactiveVisiting' => $inactive_visiting,
			'takenDates'       => array_values( $taken ),
			'localDuties'      => $duties,
			'awayDuties'       => $away_duties,
		);
	}

	/**
	 * @param array<string,mixed> $row     A ready annotated row.
	 * @param array<string,string> $created Visiting speakers this import already created, by name key.
	 * @return array<string,string> A visiting speaker this row created, by name key.
	 */
	private static function write_row( array $row, array $created ): array {
		$outline_id = $row['outlineId'] ?? null;
		$custom     = null === $outline_id && '' !== (string) ( $row['custom_title'] ?? '' );
		if ( 'away' === $row['type'] ) {
			Public_Talk_Away::create(
				array(
					'date'             => $row['date'],
					'participantId'    => $row['participantId'],
					'outlineId'        => $outline_id,
					'customOutline'    => $custom,
					'customTitle'      => $row['title'] ?? '',
					'destination'      => $row['destination'],
					'notes'            => $row['notes'],
					'programmeWrite'   => true,
					'assignmentSource' => 'import',
					'assignmentLocked' => true,
				)
			);
			return array();
		}
		$create = array(
			'date'             => $row['date'],
			'title'            => (string) ( $row['title'] ?? '' ),
			'outlineId'        => $outline_id,
			'customOutline'    => $custom,
			'status'           => 'planned',
			'notes'            => $row['notes'],
			'programmeWrite'   => true,
			'assignmentSource' => 'import',
			'assignmentLocked' => true,
		);
		// A local or visiting talk has our chairman and Watchtower reader.
		if ( isset( $row['chairmanParticipantId'] ) ) {
			$create['chairmanParticipantId'] = $row['chairmanParticipantId'];
		}
		if ( isset( $row['watchtowerReaderParticipantId'] ) ) {
			$create['watchtowerReaderParticipantId'] = $row['watchtowerReaderParticipantId'];
		}
		if ( 'local' === $row['type'] ) {
			$create['isLocal']              = true;
			$create['speakerParticipantId'] = $row['participantId'];
		} else {
			$create['isLocal']             = false;
			$create['speakerName']         = $row['speaker'];
			$create['speakerCongregation'] = $row['congregation'];
			$key                           = self::name_key( (string) $row['speaker'] . '|' . (string) $row['congregation'] );
			if ( is_string( $row['visitingSpeakerId'] ?? null ) ) {
				$create['visitingSpeakerId'] = $row['visitingSpeakerId'];
			} elseif ( isset( $created[ $key ] ) ) {
				// The same new speaker on several rows is created once.
				$create['visitingSpeakerId'] = $created[ $key ];
			} else {
				$speaker                     = Public_Talk_Outlines::create_visiting(
					array(
						'name'         => $row['speaker'],
						'congregation' => $row['congregation'],
						'contact'      => '',
						'outlineIds'   => null === $outline_id ? array() : array( $outline_id ),
					)
				);
				$create['visitingSpeakerId'] = (string) $speaker['id'];
				Public_Talks::create( $create );
				return array( $key => (string) $speaker['id'] );
			}
		}
		Public_Talks::create( $create );
		return array();
	}
}

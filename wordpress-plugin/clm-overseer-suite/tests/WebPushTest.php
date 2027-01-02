<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * An in-memory database for the Web Push queries: subscriptions, their devices,
 * the saved VAPID option row, the advisory lock and this week's assignments.
 */
final class WebPushFakeWpdb {
	public string $prefix     = 'wp_';
	public string $options    = 'wp_options';
	public string $last_error = '';
	/** @var array<string,array<string,mixed>> */
	public array $subscriptions = array();
	/** @var array<string,array<string,mixed>> */
	public array $devices = array();
	/** @var array<string,string> Saved option rows as the database holds them (serialized). */
	public array $optionRows = array();
	/** @var list<array<string,mixed>> */
	public array $weeks = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var list<array<string,string>> */
	public array $assignments = array();
	/** @var list<array<string,string>> */
	public array $meetingParts = array();
	/** @var list<array<string,string>> */
	public array $supportAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $hallDuties = array();
	/** @var list<array<string,mixed>> */
	public array $talks = array();
	/** @var list<array<string,mixed>> The hosts of visiting speakers, with their talk's date. */
	public array $talkHosts = array();
	/** @var list<array<string,mixed>> */
	public array $settingsRows = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $fieldServiceReports = array();
	/** @var list<array<string,mixed>> */
	public array $reportDelegates = array();
	/** @var list<array<string,mixed>> */
	public array $familyMembers  = array();
	/** What Audit reads after its insert. */
	public int $insert_id = 0;
	public bool $lockAvailable   = true;
	public bool $optionReadFails = false;
	/** @var list<string>|null People with something unread in their inbox; null when a test leaves the inbox out. */
	public ?array $unread = null;
	/** @var list<string> Devices whose waiting mark another run takes first. */
	public array $claimedElsewhere = array();
	/** @var (callable():void)|null What another request does right after a run has looked whether anything still waits. */
	public $afterLook = null;
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $deleted = array();

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i'    => (string) $value,
					'%d'    => (string) (int) $value,
					default => "'" . (string) $value . "'",
				};
			},
			$query
		);
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			return 1 === preg_match( "/LIKE '([^']+)'/", $query, $match ) ? $match[1] : null;
		}
		if ( str_contains( $query, 'SELECT DATABASE()' ) ) {
			return 'wordpress_test';
		}
		if ( str_contains( $query, 'GET_LOCK' ) ) {
			return $this->lockAvailable ? '1' : '0';
		}
		if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SELECT option_value' ) ) {
			if ( $this->optionReadFails ) {
				$this->last_error = 'The options table could not be read.';
				return null;
			}
			return 1 === preg_match( "/option_name = '([^']+)'/", $query, $match ) ? ( $this->optionRows[ $match[1] ] ?? null ) : null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		unset( $output );
		$this->queries[] = $query;
		$limit           = 1 === preg_match( '/LIMIT (\d+)/', $query, $match ) ? (int) $match[1] : PHP_INT_MAX;
		if ( 1 === preg_match( '/s\.(message_pending|inbox_pending) = (\d)/', $query, $match ) ) {
			list( , $column, $attempt ) = $match;
			foreach ( $this->claimedElsewhere as $claimedId ) {
				if ( isset( $this->subscriptions[ $claimedId ] ) ) {
					$this->subscriptions[ $claimedId ][ $column ] = 0;
				}
			}
			$rows = array_filter(
				$this->subscriptions,
				fn( array $row ): bool => (int) $attempt === (int) ( $row[ $column ] ?? 0 ) && $this->deviceIsLive( (string) $row['device_id'] )
			);
			ksort( $rows );
			if ( null !== $this->afterLook && str_starts_with( $query, 'SELECT s.device_id' ) ) {
				list( $other, $this->afterLook ) = array( $this->afterLook, null );
				$other();
			}
			return array_slice( array_values( $rows ), 0, $limit );
		}
		if ( str_contains( $query, 's.notify_assignments = 1' ) ) {
			$today        = 1 === preg_match( "/last_assignment_reminder_date < '([^']+)'/", $query, $match ) ? $match[1] : '';
			$participants = 1 === preg_match( '/d\.participant_id IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : null;
			$cursor       = 1 === preg_match( "/s\.device_id > '([^']*)'/", $query, $match ) ? $match[1] : '';
			$rows         = array();
			foreach ( $this->subscriptions as $id => $row ) {
				$participant = (string) ( $this->devices[ $id ]['participant_id'] ?? '' );
				$last        = $row['last_assignment_reminder_date'];
				if (
					1 !== (int) $row['notify_assignments']
					|| ( null !== $last && (string) $last >= $today )
					|| ! $this->deviceIsLive( (string) $id )
					|| '' === $participant
					|| ( null !== $participants && ! in_array( $participant, $participants, true ) )
					|| ( '' !== $cursor && strcmp( (string) $id, $cursor ) <= 0 )
				) {
					continue;
				}
				$rows[ (string) $id ] = $row + array( 'participant_id' => $participant );
			}
			if ( str_contains( $query, 'ORDER BY s.updated_at DESC' ) ) {
				uasort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $b['updated_at'], (string) $a['updated_at'] ) );
			} else {
				ksort( $rows );
			}
			return array_slice( array_values( $rows ), 0, $limit );
		}
		if ( str_contains( $query, 's.notify_reports = 1' ) ) {
			$milestoneKey = 1 === preg_match( "/last_report_reminder_key <> '([^']+)'/", $query, $match ) ? $match[1] : '';
			$participants = 1 === preg_match( '/d\.participant_id IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : null;
			$cursor       = 1 === preg_match( "/s\.device_id > '([^']*)'/", $query, $match ) ? $match[1] : '';
			$rows         = array();
			foreach ( $this->subscriptions as $id => $row ) {
				$participant = (string) ( $this->devices[ $id ]['participant_id'] ?? '' );
				$last        = $row['last_report_reminder_key'] ?? null;
				if (
					1 !== (int) ( $row['notify_reports'] ?? 1 )
					|| ( null !== $last && (string) $last === $milestoneKey )
					|| ! $this->deviceIsLive( (string) $id )
					|| '' === $participant
					|| ( null !== $participants && ! in_array( $participant, $participants, true ) )
					|| ( '' !== $cursor && strcmp( (string) $id, $cursor ) <= 0 )
				) {
					continue;
				}
				$rows[ (string) $id ] = $row + array( 'participant_id' => $participant );
			}
			ksort( $rows );
			return array_slice( array_values( $rows ), 0, $limit );
		}
		if ( str_contains( $query, 'clm_settings' ) ) {
			return $this->settingsRows;
		}
		if ( str_contains( $query, 'clm_public_talks' ) ) {
			preg_match( '/date IN \(([^)]*)\)/', $query, $match );
			$dates = self::quoted( $match[1] ?? '' );
			return array_values(
				array_filter(
					str_contains( $query, 'clm_public_talk_hosts' ) ? $this->talkHosts : $this->talks,
					static fn( array $row ): bool => in_array( $row['date'], $dates, true )
				)
			);
		}
		if ( str_contains( $query, 'clm_meeting_weeks' ) ) {
			$rows = $this->weeks;
			if ( preg_match_all( '/\(year\s*=\s*(\d+)\s+AND\s+month\s*=\s*(\d+)\)/i', $query, $matches, PREG_SET_ORDER ) > 0 ) {
				$pairs = array();
				foreach ( $matches as $pair ) {
					$pairs[ (int) $pair[1] . '-' . (int) $pair[2] ] = true;
				}
				$rows = array_values(
					array_filter(
						$rows,
						static fn( array $w ): bool => isset( $pairs[ (int) ( $w['year'] ?? 0 ) . '-' . (int) ( $w['month'] ?? 0 ) ] )
					)
				);
			} elseif ( 1 === preg_match( '/WHERE\s+year\s+BETWEEN\s+(\d+)\s+AND\s+(\d+)/i', $query, $match ) ) {
				$from = (int) $match[1];
				$to   = (int) $match[2];
				$rows = array_values(
					array_filter(
						$rows,
						static fn( array $w ): bool => (int) ( $w['year'] ?? 0 ) >= $from && (int) ( $w['year'] ?? 0 ) <= $to
					)
				);
			}
			return array_slice( $rows, 0, $limit );
		}
		if ( str_contains( $query, 'clm_congregation_events' ) ) {
			$types = 1 === preg_match( '/type IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : array();
			$start = 1 === preg_match( "/end_date\s*>=\s*'([^']+)'/", $query, $match ) ? $match[1] : '0000-01-01';
			$end   = 1 === preg_match( "/start_date\s*<=\s*'([^']+)'/", $query, $match ) ? $match[1] : '9999-12-31';
			$rows  = array_values(
				array_filter(
					$this->events,
					static fn( array $ev ): bool => ( in_array( (string) ( $ev['type'] ?? '' ), $types, true ) || 1 === (int) ( $ev['cancels_midweek'] ?? 0 ) || 1 === (int) ( $ev['cancels_weekend'] ?? 0 ) )
						&& (string) ( $ev['end_date'] ?? '' ) >= $start
						&& (string) ( $ev['start_date'] ?? '' ) <= $end
				)
			);
			return array_slice( $rows, 0, $limit );
		}
		if ( str_contains( $query, 'clm_assignments' ) && str_contains( $query, 'clm_meeting_parts' ) ) {
			$weeks   = 1 === preg_match( '/meeting_week_id IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : array();
			$partIds = array();
			foreach ( $this->meetingParts as $part ) {
				if ( in_array( (string) ( $part['meeting_week_id'] ?? '' ), $weeks, true ) ) {
					$partIds[ (string) ( $part['id'] ?? '' ) ] = true;
				}
			}
			$out = array();
			foreach ( $this->assignments as $assignment ) {
				$pid = (string) ( $assignment['participant_id'] ?? '' );
				if ( '' !== $pid && isset( $partIds[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] ) ) {
					$out[ $pid ] = array( 'participant_id' => $pid );
				}
			}
			return array_values( $out );
		}
		if ( str_contains( $query, 'clm_support_assignments' ) ) {
			$weeks = 1 === preg_match( '/meeting_week_id IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : array();
			return array_values( array_filter( $this->supportAssignments, static fn( array $row ): bool => in_array( $row['meeting_week_id'], $weeks, true ) ) );
		}
		if ( str_contains( $query, 'clm_hall_duties' ) ) {
			$dates = 1 === preg_match( '/hd\.week_start IN \(([^)]*)\)/', $query, $match ) ? self::quoted( $match[1] ) : array();
			$today = 1 === preg_match( "/p\.leave_date >= '([^']+)'/", $query, $match ) ? $match[1] : '0000-01-01';
			$groups = array();
			foreach ( $this->hallDuties as $hd ) {
				$groupId = $hd['group_id'] ?? null;
				if ( null !== $groupId && in_array( (string) ( $hd['week_start'] ?? '' ), $dates, true ) ) {
					$groups[ (int) $groupId ] = true;
				}
			}
			$out = array();
			foreach ( $this->participants as $p ) {
				$pid     = (string) ( $p['id'] ?? '' );
				$groupId = $p['group_id'] ?? null;
				$leave   = $p['leave_date'] ?? null;
				if (
					'' === $pid
					|| null === $groupId
					|| ! isset( $groups[ (int) $groupId ] )
					|| 1 !== (int) ( $p['active'] ?? 0 )
					|| ( null !== $leave && (string) $leave < $today )
				) {
					continue;
				}
				$out[ $pid ] = array( 'participant_id' => $pid );
			}
			return array_values( $out );
		}
		// Congregation events, meeting parts, the service schedule and public talks: none in these tests.
		return array();
	}

	/** @return list<string> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, 'SELECT DISTINCT d.participant_id' ) && str_contains( $query, 's.inbox_pending > 0' ) ) {
			$waiting = array_keys( array_filter( $this->subscriptions, static fn( array $row ): bool => 0 < (int) ( $row['inbox_pending'] ?? 0 ) ) );
			return array_values( array_unique( array_filter( array_map( fn( string $id ): string => (string) ( $this->devices[ $id ]['participant_id'] ?? '' ), array_map( 'strval', $waiting ) ) ) ) );
		}
		if ( str_contains( $query, 'clm_field_service_reports' ) ) {
			$month    = 1 === preg_match( '/r\.month = (\d+)/', $query, $m ) ? (int) $m[1] : 0;
			$year     = 1 === preg_match( '/r\.year = (\d+)/', $query, $m ) ? (int) $m[1] : 0;
			$monthEnd = 1 === preg_match( "/p\.join_date <= '([^']+)'/", $query, $m ) ? $m[1] : '9999-12-31';
			$today    = 1 === preg_match( "/p\.leave_date >= '([^']+)'/", $query, $m ) ? $m[1] : '0000-01-01';
			$reported = array();
			foreach ( $this->fieldServiceReports as $rep ) {
				if ( (int) $rep['month'] === $month && (int) $rep['year'] === $year ) {
					$reported[ (string) $rep['participant_id'] ] = true;
				}
			}
			$out = array();
			foreach ( $this->participants as $p ) {
				$pid = (string) $p['id'];
				if ( 1 !== (int) ( $p['active'] ?? 0 ) || isset( $reported[ $pid ] ) ) {
					continue;
				}
				$join  = $p['join_date'] ?? null;
				$leave = $p['leave_date'] ?? null;
				if ( null !== $join && (string) $join > $monthEnd ) {
					continue;
				}
				if ( null !== $leave && (string) $leave < $today ) {
					continue;
				}
				$out[] = $pid;
			}
			sort( $out );
			return $out;
		}
		if ( str_contains( $query, 'clm_report_delegates' ) ) {
			$today    = 1 === preg_match( "/dp\.leave_date >= '([^']+)'/", $query, $m ) ? $m[1] : '0000-01-01';
			$subjects = 1 === preg_match( '/d\.subject_participant_id IN \(([^)]*)\)/', $query, $m ) ? self::quoted( $m[1] ) : array();
			$active   = array();
			foreach ( $this->participants as $p ) {
				$leave = $p['leave_date'] ?? null;
				if ( 1 === (int) ( $p['active'] ?? 0 ) && ( null === $leave || (string) $leave >= $today ) ) {
					$active[ (string) $p['id'] ] = true;
				}
			}
			$out = array();
			foreach ( $this->reportDelegates as $d ) {
				$did = (string) $d['delegate_participant_id'];
				if (
					null === ( $d['revoked_at'] ?? null )
					&& isset( $active[ $did ] )
					&& in_array( (string) $d['subject_participant_id'], $subjects, true )
				) {
					$out[ $did ] = $did;
				}
			}
			return array_values( $out );
		}
		if ( str_contains( $query, 'clm_emergency_family_members' ) ) {
			$today    = 1 === preg_match( "/dp\.leave_date >= '([^']+)'/", $query, $m ) ? $m[1] : '0000-01-01';
			$subjects = 1 === preg_match( '/other\.participant_id IN \(([^)]*)\)/', $query, $m ) ? self::quoted( $m[1] ) : array();
			$active   = array();
			foreach ( $this->participants as $p ) {
				$leave = $p['leave_date'] ?? null;
				if ( 1 === (int) ( $p['active'] ?? 0 ) && ( null === $leave || (string) $leave >= $today ) ) {
					$active[ (string) $p['id'] ] = true;
				}
			}
			$out = array();
			foreach ( $this->familyMembers as $me ) {
				$mid = (string) $me['participant_id'];
				if ( 1 !== (int) ( $me['can_report_for_family'] ?? 0 ) || ! isset( $active[ $mid ] ) ) {
					continue;
				}
				foreach ( $this->familyMembers as $other ) {
					if (
						$other['family_id'] === $me['family_id']
						&& (string) $other['participant_id'] !== $mid
						&& in_array( (string) $other['participant_id'], $subjects, true )
					) {
						$out[ $mid ] = $mid;
					}
				}
			}
			return array_values( $out );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$this->queries[] = $query;
		return 1 === preg_match( "/WHERE (?:s\.)?device_id = '([^']+)'/", $query, $match ) ? ( $this->subscriptions[ $match[1] ] ?? null ) : null;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( 1 === preg_match( '/SET (message_pending|inbox_pending) = ([23]) WHERE device_id IN \(([^)]*)\) AND \1 = 0/', $query, $match ) ) {
			$changed = 0;
			foreach ( self::quoted( $match[3] ) as $id ) {
				if ( isset( $this->subscriptions[ $id ] ) && 0 === (int) $this->subscriptions[ $id ][ $match[1] ] ) {
					$this->subscriptions[ $id ][ $match[1] ] = (int) $match[2];
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( "/SET s\.message_pending = 1 WHERE s\.notify_messages = 1 AND NOT \( d\.mode = 'admin' AND d\.wp_user_id <=> (\d+) \) AND NOT \( d\.participant_id <=> '([^']*)' \)$/", $query, $match ) ) {
			$changed = 0;
			foreach ( $this->subscriptions as $id => $row ) {
				$device = $this->devices[ $id ] ?? array();
				$own    = ( 'admin' === ( $device['mode'] ?? '' ) && (int) $match[1] === ( $device['wp_user_id'] ?? null ) )
					|| ( $device['participant_id'] ?? null ) === $match[2];
				if ( 1 === (int) $row['notify_messages'] && 1 !== (int) $row['message_pending'] && ! $own ) {
					$this->subscriptions[ $id ]['message_pending'] = 1;
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( '/SET (message_pending|inbox_pending) = 0 WHERE device_id IN \(([^)]*)\) AND \1 = (\d)/', $query, $match ) ) {
			$changed = 0;
			foreach ( self::quoted( $match[2] ) as $id ) {
				if ( (int) $match[3] === (int) ( $this->subscriptions[ $id ][ $match[1] ] ?? 0 ) ) {
					$this->subscriptions[ $id ][ $match[1] ] = 0;
					if ( ! in_array( $id, $this->claimedElsewhere, true ) ) {
						++$changed;
					}
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( "/SET message_pending = 0 WHERE device_id = '([^']+)' AND message_pending = 1/", $query, $match ) ) {
			$id      = $match[1];
			$waiting = 1 === (int) ( $this->subscriptions[ $id ]['message_pending'] ?? 0 );
			if ( $waiting ) {
				$this->subscriptions[ $id ]['message_pending'] = 0;
			}
			return $waiting && ! in_array( $id, $this->claimedElsewhere, true ) ? 1 : 0;
		}
		if ( str_contains( $query, 'SET s.inbox_pending = 1' ) ) {
			$participants = 1 === preg_match( '/d\.participant_id IN \(([^)]*)\)/', $query, $m ) ? self::quoted( $m[1] ) : array();
			$changed      = 0;
			foreach ( $this->subscriptions as $id => $row ) {
				$pid = (string) ( $this->devices[ $id ]['participant_id'] ?? '' );
				if (
					1 === (int) ( $row['notify_inbox'] ?? 1 )
					&& $this->deviceIsLive( (string) $id )
					&& in_array( $pid, $participants, true )
					&& 1 !== (int) ( $row['inbox_pending'] ?? 0 )
				) {
					$this->subscriptions[ $id ]['inbox_pending'] = 1;
					++$changed;
				}
			}
			return $changed;
		}
		if ( null !== $this->unread && str_contains( $query, 'SET s.inbox_pending = 0' ) && str_contains( $query, 'n.id IS NULL' ) ) {
			$people  = 1 === preg_match( '/d\.participant_id IN \(([^)]*)\)/', $query, $m ) ? self::quoted( $m[1] ) : array();
			$changed = 0;
			foreach ( $this->subscriptions as $id => $row ) {
				$person = (string) ( $this->devices[ $id ]['participant_id'] ?? '' );
				if ( 0 < (int) ( $row['inbox_pending'] ?? 0 ) && in_array( $person, $people, true ) && ! in_array( $person, $this->unread, true ) ) {
					$this->subscriptions[ $id ]['inbox_pending'] = 0;
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( "/SET inbox_pending = 0 WHERE device_id = '([^']+)' AND inbox_pending = 1/", $query, $match ) ) {
			$id      = $match[1];
			$waiting = 1 === (int) ( $this->subscriptions[ $id ]['inbox_pending'] ?? 0 );
			if ( $waiting ) {
				$this->subscriptions[ $id ]['inbox_pending'] = 0;
			}
			return $waiting && ! in_array( $id, $this->claimedElsewhere, true ) ? 1 : 0;
		}
		if ( 1 === preg_match( "/SET last_assignment_reminder_date = '([^']+)' WHERE device_id IN \(([^)]*)\)/", $query, $match ) ) {
			$today   = $match[1];
			$changed = 0;
			foreach ( self::quoted( $match[2] ) as $id ) {
				if ( isset( $this->subscriptions[ $id ] ) ) {
					$this->subscriptions[ $id ]['last_assignment_reminder_date'] = $today;
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( "/SET last_report_reminder_key = '([^']+)' WHERE device_id IN \(([^)]*)\)/", $query, $match ) ) {
			$key     = $match[1];
			$changed = 0;
			foreach ( self::quoted( $match[2] ) as $id ) {
				if ( isset( $this->subscriptions[ $id ] ) ) {
					$this->subscriptions[ $id ]['last_report_reminder_key'] = $key;
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( '/SET failed_attempts = (\d+) WHERE device_id IN \(([^)]*)\)/', $query, $match ) ) {
			$attempts = (int) $match[1];
			$changed  = 0;
			foreach ( self::quoted( $match[2] ) as $id ) {
				if ( isset( $this->subscriptions[ $id ] ) ) {
					$this->subscriptions[ $id ]['failed_attempts'] = $attempts;
					++$changed;
				}
			}
			return $changed;
		}
		if ( 1 === preg_match( '/DELETE FROM (\S+) WHERE device_id IN \(([^)]*)\)/', $query, $match ) ) {
			$table   = $match[1];
			$changed = 0;
			foreach ( self::quoted( $match[2] ) as $id ) {
				$this->deleted[] = $table . ':' . $id;
				if ( isset( $this->subscriptions[ $id ] ) ) {
					unset( $this->subscriptions[ $id ] );
					++$changed;
				}
			}
			return $changed;
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null ): int {
		unset( $table, $format, $whereFormat );
		$id = (string) ( $where['device_id'] ?? '' );
		if ( ! isset( $this->subscriptions[ $id ] ) ) {
			return 0;
		}
		$this->subscriptions[ $id ] = array_merge( $this->subscriptions[ $id ], $data );
		return 1;
	}

	/** Audit rows are accepted and not kept. */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $table, $data, $format );
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $whereFormat = null ): int {
		unset( $whereFormat );
		$id              = (string) ( $where['device_id'] ?? '' );
		$this->deleted[] = $table . ':' . $id;
		unset( $this->subscriptions[ $id ] );
		return 1;
	}

	private function deviceIsLive( string $id ): bool {
		$device = $this->devices[ $id ] ?? null;
		return is_array( $device ) && null === $device['revoked_at'] && (string) $device['refresh_expires_at'] >= gmdate( 'Y-m-d H:i:s' );
	}

	/** @return list<string> */
	private static function quoted( string $list ): array {
		preg_match_all( "/'([^']*)'/", $list, $matches );
		return $matches[1];
	}
}

final class WebPushTest extends TestCase {
	private mixed $previousWpdb = null;
	/** @var array<string,mixed> */
	private array $previousOptions = array();
	/** @var array<string,mixed> */
	private array $previousHttp     = array();
	private mixed $previousTimezone = null;
	private mixed $previousProfile  = null;
	private mixed $previousNow      = null;

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb     = $GLOBALS['wpdb'];
		$this->previousOptions  = $GLOBALS['clm_test_options'];
		$this->previousHttp     = $GLOBALS['clm_test_http'] ?? array();
		$this->previousTimezone = $GLOBALS['clm_test_timezone'] ?? null;
		$this->previousProfile  = $GLOBALS['clm_test_congregation_profile'] ?? null;
		$this->previousNow      = $GLOBALS['clm_test_now'] ?? null;
		unset(
			$GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ],
			$GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ],
			$GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ],
			$GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ],
			$GLOBALS['clm_test_http_validate_url']
		);
		self::forgetRetryEvents();
		$GLOBALS['clm_test_single_events']    = array();
		$GLOBALS['clm_test_cron_spawns']      = 0;
		$GLOBALS['clm_test_option_adds']      = array();
		$GLOBALS['clm_test_option_updates']   = array();
		$GLOBALS['clm_test_ext_object_cache'] = false;
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_http']          = array(
			'calls'    => array(),
			'response' => array(
				'response' => array( 'code' => 201 ),
				'headers'  => array(),
				'body'     => '',
			),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']             = $this->previousWpdb;
		$GLOBALS['clm_test_options'] = $this->previousOptions;
		$GLOBALS['clm_test_http']    = $this->previousHttp;
		Web_Push::set_clock_for_tests( null );
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_ext_object_cache'] = false;
		unset( $GLOBALS['clm_test_filters']['pre_http_request'], $GLOBALS['clm_test_filters']['https_ssl_verify'], $GLOBALS['clm_test_filters']['http_headers_useragent'] );
		unset(
			$GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ],
			$GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ],
			$GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ],
			$GLOBALS['clm_test_http_validate_url']
		);
		self::forgetRetryEvents();
		unset( $GLOBALS['clm_test_site_events'] );
		foreach ( array( 'other_plugin_done', 'other_plugin_job', 'other_plugin_late_job' ) as $event ) {
			unset( $GLOBALS['clm_test_scheduled'][ $event ] );
		}
		if ( null === $this->previousTimezone ) {
			unset( $GLOBALS['clm_test_timezone'] );
		} else {
			$GLOBALS['clm_test_timezone'] = $this->previousTimezone;
		}
		if ( null === $this->previousProfile ) {
			unset( $GLOBALS['clm_test_congregation_profile'] );
		} else {
			$GLOBALS['clm_test_congregation_profile'] = $this->previousProfile;
		}
		if ( null === $this->previousNow ) {
			unset( $GLOBALS['clm_test_now'] );
		} else {
			$GLOBALS['clm_test_now'] = $this->previousNow;
		}
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		parent::tearDown();
	}

	/** Each kind and try has an event of its own. */
	private static function forgetRetryEvents(): void {
		foreach ( array_keys( $GLOBALS['clm_test_scheduled'] ) as $event ) {
			if ( str_starts_with( (string) $event, Web_Push::RETRY_HOOK ) ) {
				unset( $GLOBALS['clm_test_scheduled'][ $event ] );
			}
		}
	}

	/** As WP-Cron does: the event is taken off the list, then its callback runs. */
	private static function runRetry( string $kind, int $attempt ): void {
		unset( $GLOBALS['clm_test_scheduled'][ clm_test_event_key( Web_Push::RETRY_HOOK, array( $kind, $attempt ) ) ] );
		Web_Push::run_retry_delivery( $kind, $attempt );
	}

	public function test_encrypt_payload_round_trips_rfc8291_aes128gcm(): void {
		$uaKey = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		self::assertNotFalse( $uaKey );
		$details = openssl_pkey_get_details( $uaKey );
		self::assertIsArray( $details );
		$uaPublic   = "\x04"
			. str_pad( (string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT )
			. str_pad( (string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT );
		$authSecret = random_bytes( 16 );
		$plaintext  = Web_Push::generic_payload_json( 'message' );

		$body = Web_Push::encrypt_payload( $plaintext, $uaPublic, $authSecret );

		// Parse RFC 8291 header: salt (16) + rs (4) + idlen (1 == 65) + asPublic (65).
		self::assertGreaterThan( 86 + 16, strlen( $body ) );
		$salt = substr( $body, 0, 16 );
		$rs   = unpack( 'Nrs', substr( $body, 16, 4 ) );
		self::assertIsArray( $rs );
		self::assertSame( 4096, $rs['rs'] );
		self::assertSame( 65, ord( $body[20] ) );
		$asPublic = substr( $body, 21, 65 );
		$tag      = substr( $body, -16 );
		$ct       = substr( $body, 86, -16 );

		// Build SPKI PEM for asPublic and derive shared secret from the subscriber's private key.
		$spkiPrefix = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' );
		self::assertIsString( $spkiPrefix );
		$asPem = "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split( base64_encode( $spkiPrefix . $asPublic ), 64, "\n" )
			. "-----END PUBLIC KEY-----\n";
		$asKey = openssl_pkey_get_public( $asPem );
		self::assertNotFalse( $asKey );

		$sharedSecret = openssl_pkey_derive( $asKey, $uaKey, 32 );
		self::assertIsString( $sharedSecret );
		$sharedSecret = str_pad( $sharedSecret, 32, "\x00", STR_PAD_LEFT );

		$ikm       = hash_hkdf( 'sha256', $sharedSecret, 32, "WebPush: info\x00" . $uaPublic . $asPublic, $authSecret );
		$cek       = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt );
		$nonce     = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt );
		$decrypted = openssl_decrypt( $ct, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '' );

		// The text, the delimiter of the last record (RFC 8188), then zeros up to one size for every notice.
		self::assertSame( str_pad( $plaintext . "\x02", 128, "\x00" ), $decrypted );
	}

	public function test_every_kind_of_notice_has_the_same_size_for_the_push_service(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		foreach ( array( 'message', 'inbox', 'assignment', 'report_reminder', 'test' ) as $kind ) {
			self::assertLessThan( 128, strlen( Web_Push::generic_payload_json( $kind ) ), "$kind still fits with its delimiter." );
			self::assertSame( 'sent', Web_Push::send_to_subscription_row( $db->subscriptions['dev-a'], $kind ) );
		}
		$sizes = array_map( static fn( array $call ): int => strlen( (string) $call['args']['body'] ), $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( array_fill( 0, 5, 16 + 4 + 1 + 65 + 128 + 16 ), $sizes );
	}

	public function test_vapid_header_produces_verifiable_es256_jwt(): void {
		$ec = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		self::assertNotFalse( $ec );
		$details        = openssl_pkey_get_details( $ec );
		$pubRaw         = "\x04"
			. str_pad( (string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT )
			. str_pad( (string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT );
		$pubB64         = Web_Push::base64url_encode( $pubRaw );
		$now            = 1900000000;
		$endpointOrigin = new \ReflectionMethod( Web_Push::class, 'endpoint_origin' );
		$aud            = $endpointOrigin->invoke( null, 'https://web.push.apple.com/QM123' );
		$buildHeader    = new \ReflectionMethod( Web_Push::class, 'build_vapid_header_with_key' );
		$headerStr      = $buildHeader->invoke(
			null,
			$aud,
			$pubB64,
			$ec,
			'https://congregation.example/',
			$now
		);

		$m = array();
		self::assertSame(
			1,
			preg_match( '/^vapid t=([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+), k=([A-Za-z0-9_-]+)$/', $headerStr, $m )
		);
		self::assertSame( $pubB64, $m[3] );

		list( $hB64, $cB64 ) = explode( '.', $m[1], 2 );
		$hdr                 = json_decode( Web_Push::base64url_decode_strict( $hB64 ), true );
		$claims              = json_decode( Web_Push::base64url_decode_strict( $cB64 ), true );
		self::assertSame(
			array(
				'typ' => 'JWT',
				'alg' => 'ES256',
			),
			$hdr
		);
		self::assertSame( 'https://web.push.apple.com', $claims['aud'] );
		self::assertSame( $now + 43200, $claims['exp'] );
		self::assertSame( 'https://congregation.example/', $claims['sub'] );

		$rawSig = Web_Push::base64url_decode_strict( $m[2] );
		self::assertSame( 64, strlen( $rawSig ) );
		$derSig = self::rawEcdsaP256ToDer( $rawSig );
		$pubKey = openssl_pkey_get_details( $ec )['key'];
		self::assertSame( 1, openssl_verify( $m[1], $derSig, $pubKey, OPENSSL_ALGO_SHA256 ) );
	}

	public function test_subscription_validation_allows_vendor_hosts_and_blocks_ssrf(): void {
		$validKeys = array(
			'p256dh' => Web_Push::base64url_encode( self::subscriberPublicKey() ),
			'auth'   => Web_Push::base64url_encode( str_repeat( "\x32", 16 ) ),
		);

		foreach ( array(
			'https://web.push.apple.com/QMxyz',
			'https://fcm.googleapis.com/fcm/send/abc123',
			// Chrome also hands out subscriptions on this host.
			'https://jmt17.google.com/fcm/send/abc123',
			'https://updates.push.services.mozilla.com/wpush/v2/def456',
			'https://wns2-bl2p.notify.windows.com/w/?token=xyz',
		) as $endpoint ) {
			$validated = Web_Push::validate_subscription_input(
				array(
					'endpoint' => $endpoint,
					'keys'     => $validKeys,
				)
			);
			self::assertSame( $endpoint, $validated['endpoint'] );
			self::assertTrue( $validated['notifyMessages'] );
			self::assertTrue( $validated['notifyAssignments'] );
			self::assertTrue( $validated['notifyInbox'] );
		}

		// An older page that sends no inbox choice keeps its assignment choice for the inbox.
		$base = array(
			'endpoint' => 'https://web.push.apple.com/QMxyz',
			'keys'     => $validKeys,
		);
		self::assertFalse( Web_Push::validate_subscription_input( $base + array( 'notifyAssignments' => false ) )['notifyInbox'] );
		self::assertTrue( Web_Push::validate_subscription_input( $base + array( 'notifyAssignments' => true ) )['notifyInbox'] );
		self::assertTrue(
			Web_Push::validate_subscription_input(
				$base + array(
					'notifyAssignments' => false,
					'notifyInbox'       => true,
				)
			)['notifyInbox']
		);
		self::assertFalse( Web_Push::validate_subscription_input( $base + array( 'notifyInbox' => false ) )['notifyInbox'] );

		foreach ( array(
			'http://web.push.apple.com/QMxyz',
			'https://127.0.0.1/push',
			'https://169.254.169.254/latest/meta-data',
			'https://localhost/push',
			'https://user:pass@web.push.apple.com/QMxyz',
			'https://web.push.apple.com:8443/QMxyz',
			'https://evil.example/push',
			'https://push.apple.com.evil.example/push',
		) as $badEndpoint ) {
			try {
				Web_Push::validate_subscription_input(
					array(
						'endpoint' => $badEndpoint,
						'keys'     => $validKeys,
					)
				);
				self::fail( "Expected rejection for $badEndpoint" );
			} catch ( Domain_Error $e ) {
				self::assertSame( 400, $e->status() );
			}
		}

		try {
			Web_Push::validate_subscription_input(
				array(
					'endpoint' => 'https://web.push.apple.com/QMxyz',
					'keys'     => array(
						'p256dh' => Web_Push::base64url_encode( "\x02" . str_repeat( "\x21", 32 ) ),
						'auth'   => $validKeys['auth'],
					),
				)
			);
			self::fail( 'Compressed p256dh key should be rejected.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 'invalid_push_keys', $e->error_code() );
		}

		// The right length and prefix, but not a point on the curve: no notice could ever be encrypted for it.
		try {
			Web_Push::validate_subscription_input(
				array(
					'endpoint' => 'https://web.push.apple.com/QMxyz',
					'keys'     => array(
						'p256dh' => Web_Push::base64url_encode( "\x04" . str_repeat( "\x21", 64 ) ),
						'auth'   => $validKeys['auth'],
					),
				)
			);
			self::fail( 'A p256dh key that is not on the curve should be rejected.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 400, $e->status() );
			self::assertSame( 'invalid_push_keys', $e->error_code() );
		}
	}

	public function test_generic_payloads_contain_no_pii_and_410_deletes_subscription(): void {
		foreach ( array( 'message', 'assignment', 'test' ) as $kind ) {
			$decoded = json_decode( Web_Push::generic_payload_json( $kind ), true );
			self::assertSame(
				array(
					'type' => $kind,
					'tag'  => 'clm-' . $kind,
					'url'  => '/clm/app/',
				),
				$decoded
			);
		}

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;

		$deviceId = 'dev-web-1';
		$row      = self::subscriptionRow( $deviceId, 'https://web.push.apple.com/QMgone' );

		self::assertSame( 'sent', Web_Push::send_to_subscription_row( $row, 'message' ) );
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
		$sentCall = $GLOBALS['clm_test_http']['calls'][0];
		self::assertSame( 'aes128gcm', $sentCall['args']['headers']['Content-Encoding'] );
		self::assertStringStartsWith( 'vapid t=', $sentCall['args']['headers']['Authorization'] );
		self::assertSame( array(), $db->deleted );

		$GLOBALS['clm_test_http']['response'] = array(
			'response' => array( 'code' => 410 ),
			'headers'  => array(),
			'body'     => '',
		);
		self::assertSame( 'gone', Web_Push::send_to_subscription_row( $row, 'assignment' ) );
		self::assertSame( array( 'wp_clm_web_push_subscriptions:dev-web-1' ), $db->deleted );
	}

	public function test_a_new_message_only_queues_the_notices_and_cron_sends_each_one_once(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2', array( 'notify_messages' => 0 ) );
		self::seed( $db, 'dev-c', 'p-3' );
		self::seed( $db, 'dev-d', 'p-4' );
		$db->devices['dev-d']['revoked_at'] = '2026-01-01 00:00:00';

		// Sending the message contacts no push service: the sender never waits for them.
		Web_Push::queue_new_message();
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
		self::assertSame(
			array(
				'dev-a' => 1,
				'dev-b' => 0,
				'dev-c' => 1,
				'dev-d' => 1,
			),
			array_map( static fn( array $row ): int => (int) $row['message_pending'], $db->subscriptions )
		);
		self::assertSame( array( Web_Push::MESSAGE_HOOK ), $GLOBALS['clm_test_single_events'] );
		self::assertSame( 1, $GLOBALS['clm_test_cron_spawns'] );

		// A second message before WP-Cron ran needs no second event.
		Web_Push::queue_new_message();
		self::assertSame( array( Web_Push::MESSAGE_HOOK ), $GLOBALS['clm_test_single_events'] );

		$announcements = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Announcements.php' );
		self::assertStringContainsString( 'Web_Push::queue_new_message( (int) $author->ID, $audience_type, $audience_group_id, $writer[\'participantId\'] );', $announcements );
		self::assertStringNotContainsString( 'send_to_subscription_row', $announcements );
		$jobs = (string) file_get_contents( ( new ReflectionClass( Jobs::class ) )->getFileName() );
		self::assertStringContainsString( "add_action( Web_Push::MESSAGE_HOOK, array( Web_Push::class, 'run_message_delivery' ), 10, 0 );", $jobs );
		self::assertStringContainsString( "array( Web_Push::class, 'run_hourly_job' )", $jobs );

		// WP-Cron sends. Another run that took dev-c first sends that one itself; a revoked device gets nothing.
		$db->claimedElsewhere = array( 'dev-c' );
		self::assertSame( 1, Web_Push::deliver_pending_messages() );
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 'https://web.push.apple.com/dev-a', $GLOBALS['clm_test_http']['calls'][0]['url'] );
		self::assertSame( 3, $GLOBALS['clm_test_http']['calls'][0]['args']['timeout'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-a']['message_pending'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-c']['message_pending'] );

		// Nothing is waiting any more, so a second run (the hourly job, say) sends nothing twice.
		self::assertSame( 0, Web_Push::deliver_pending_messages() );
		Web_Push::run_message_delivery();
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );

		// Inbox updates target only the named participants with notify_inbox = 1.
		$inbox_db        = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $inbox_db;
		self::seed( $inbox_db, 'dev-1', 'p-1' );
		self::seed( $inbox_db, 'dev-2', 'p-2', array( 'notify_inbox' => 0 ) );
		self::seed( $inbox_db, 'dev-3', 'p-3' );
		$GLOBALS['clm_test_http']['calls'] = array();
		$GLOBALS['clm_test_single_events'] = array();
		$GLOBALS['clm_test_cron_spawns']   = 0;
		Web_Push::queue_inbox_updates( array( 'p-1', 'p-2' ) );
		self::assertSame(
			array(
				'dev-1' => 1,
				'dev-2' => 0,
				'dev-3' => 0,
			),
			array_map( static fn( array $row ): int => (int) ( $row['inbox_pending'] ?? 0 ), $inbox_db->subscriptions )
		);
		self::assertSame( array( Web_Push::INBOX_HOOK ), $GLOBALS['clm_test_single_events'] );
		self::assertSame( 1, Web_Push::deliver_pending_inbox() );
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 'https://web.push.apple.com/dev-1', $GLOBALS['clm_test_http']['calls'][0]['url'] );
		self::assertSame( 0, Web_Push::deliver_pending_inbox() );
		self::assertStringContainsString( '"type":"inbox"', Web_Push::generic_payload_json( 'inbox' ) );

		// Every waiting device is reached, however many there are.
		$many            = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $many;
		for ( $index = 0; $index < 205; $index++ ) {
			self::seed( $many, sprintf( 'dev-%03d', $index ), 'p-' . $index );
		}
		$GLOBALS['clm_test_http']['calls'] = array();
		Web_Push::queue_new_message();
		self::assertSame( 205, Web_Push::deliver_pending_messages() );
		self::assertCount( 205, array_unique( array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) ) );
	}

	public function test_an_approved_notice_wakes_neither_its_author_nor_who_approved_it(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-author', 'p-author' );
		self::seedAdministrator( $db, 'dev-author-admin', 7, 'p-author' );
		self::seedAdministrator( $db, 'dev-approver', 8, 'p-approver' );
		self::seed( $db, 'dev-approver-own', 'p-approver' );
		self::seedAdministrator( $db, 'dev-other-admin', 9, null );
		self::seed( $db, 'dev-publisher', 'p-1' );
		$waiting = static function () use ( $db ): array {
			$ids = array_keys( array_filter( $db->subscriptions, static fn( array $row ): bool => 1 === (int) $row['message_pending'] ) );
			foreach ( $ids as $id ) {
				$db->subscriptions[ $id ]['message_pending'] = 0;
			}
			return $ids;
		};

		// The author hears of the approval in their own Inbox, on each of their devices.
		Web_Push::queue_new_message( 8, 'all', null, 'p-author' );
		self::assertSame( array( 'dev-approver-own', 'dev-other-admin', 'dev-publisher' ), $waiting() );

		// An account without a publisher wrote it: nobody is left out for having none.
		Web_Push::queue_new_message( 8, 'all', null, '' );
		self::assertSame( array( 'dev-author', 'dev-author-admin', 'dev-approver-own', 'dev-other-admin', 'dev-publisher' ), $waiting() );
	}

	public function test_a_notice_the_push_service_did_not_take_is_tried_three_times_and_then_given_up(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-ok', 'p-1' );
		self::seed( $db, 'dev-down', 'p-2' );
		$down                                 = self::httpAnswer( 503 );
		$GLOBALS['clm_test_http']['response'] = static function ( string $url ) use ( &$down ): mixed {
			return str_contains( $url, 'dev-down' ) ? $down : self::httpAnswer( 201 );
		};

		Web_Push::queue_new_message();
		$before = time();
		self::assertSame( 1, Web_Push::deliver_pending_messages() );
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'], 'One pass tries a device once.' );
		self::assertSame( 0, (int) $db->subscriptions['dev-ok']['message_pending'] );
		self::assertSame( 2, (int) $db->subscriptions['dev-down']['message_pending'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-down']['failed_attempts'], 'An outage is not a refusal.' );
		$second = clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 2 ) );
		$third  = clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 3 ) );
		self::assertGreaterThanOrEqual( $before + 60, $GLOBALS['clm_test_scheduled'][ $second ] );
		self::assertArrayNotHasKey( $third, $GLOBALS['clm_test_scheduled'] );

		// Every other pass leaves it alone: the event queued with the message, the hourly job, and a try that is not due.
		Web_Push::run_message_delivery();
		Web_Push::run_hourly_job();
		Web_Push::run_retry_delivery( 'message', 3 );
		Web_Push::run_retry_delivery( 'inbox', 2 );
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 2, (int) $db->subscriptions['dev-down']['message_pending'] );

		// A timeout counts like an outage. The device that has its notice is left alone.
		$down = new WP_Error( 'http_request_failed', 'Timed out.' );
		unset( $GLOBALS['clm_test_scheduled'][ $second ] );
		Web_Push::run_retry_delivery( 'message', 2 );
		self::assertCount( 3, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 3, (int) $db->subscriptions['dev-down']['message_pending'] );
		self::assertGreaterThanOrEqual( $before + 300, $GLOBALS['clm_test_scheduled'][ $third ], 'The third try has its own, longer wait.' );

		unset( $GLOBALS['clm_test_scheduled'][ $third ] );
		Web_Push::run_retry_delivery( 'message', 3 );
		self::assertCount( 4, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-down']['message_pending'], 'The third try is the last.' );
		self::assertArrayNotHasKey( $second, $GLOBALS['clm_test_scheduled'] );
		self::assertArrayNotHasKey( $third, $GLOBALS['clm_test_scheduled'] );
		self::assertSame(
			array(
				'sent'    => 1,
				'failed'  => 3,
				'removed' => 0,
				'lost'    => 1,
			),
			Web_Push::delivery_stats()
		);
		$health = \CLM\OverseerSuite\Security_Hardening::test_push_delivery();
		self::assertSame( 'recommended', $health['status'] );
		self::assertStringContainsString( 'accepted 1, 3 tries failed, 1 message or inbox notices were given up', $health['description'] );
		unset( $GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ] );
		$quiet = \CLM\OverseerSuite\Security_Hardening::test_push_delivery();
		self::assertSame( 'good', $quiet['status'] );
		self::assertStringContainsString( 'no push notifications lately', $quiet['label'], 'Nothing sent is not the same as accepted.' );

		// The next message starts again from the first try.
		$down = self::httpAnswer( 201 );
		Web_Push::queue_new_message();
		self::assertSame( 1, (int) $db->subscriptions['dev-down']['message_pending'] );
		self::assertSame( 2, Web_Push::deliver_pending_messages() );
	}

	public function test_an_inbox_retry_never_takes_the_place_of_a_newer_notice_and_a_refusal_is_not_retried(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-refused', 'p-2' );
		Web_Push::queue_inbox_updates( array( 'p-1', 'p-2' ) );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 500 );
		Web_Push::deliver_pending_inbox();
		self::assertSame( 2, (int) $db->subscriptions['dev-a']['inbox_pending'] );
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['inbox_pending'], 'A newer notice gets all its tries.' );

		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 403 );
		self::runRetry( 'inbox', 2 );
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['inbox_pending'], 'The retry leaves the newer one to its own pass.' );
		self::assertSame( 0, (int) $db->subscriptions['dev-refused']['inbox_pending'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-refused']['failed_attempts'] );
	}

	public function test_the_android_fixture_is_what_the_plugin_sends_and_takes(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-android-push-v1.json' ), true, 16, JSON_THROW_ON_ERROR );
		foreach ( $fixture['pushes'] as $push ) {
			self::assertSame( $push['payload'], Web_Push::generic_payload_json( $push['type'] ) );
		}
		$validated = Web_Push::validate_subscription_input( $fixture['subscription'] );
		self::assertSame( $fixture['subscription']['endpoint'], $validated['endpoint'] );
		self::assertFalse( $validated['notifyAssignments'] );
		self::assertTrue( $validated['notifyReports'] );

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$db->devices['dev-android'] = array(
			'participant_id'     => 'p-1',
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		self::assertSame( array_keys( $fixture['status'] ), array_keys( Web_Push::status_for_device( 'dev-android' ) ) );
	}

	public function test_google_must_say_gone_three_times_before_a_subscription_is_removed(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-android', 'p-1', array(), 'https://fcm.googleapis.com/fcm/send/dev-android' );
		self::seed( $db, 'dev-iphone', 'p-2' );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 410 );
		Web_Push::queue_new_message();
		Web_Push::deliver_pending_messages();
		self::assertArrayNotHasKey( 'dev-iphone', $db->subscriptions, 'Apple means it the first time.' );
		self::assertSame( 1, (int) $db->subscriptions['dev-android']['failed_attempts'] );
		self::assertSame( 2, (int) $db->subscriptions['dev-android']['message_pending'], 'The notice is tried again.' );

		// Accepted on the second try: the count starts over.
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		self::runRetry( 'message', 2 );
		self::assertSame( 0, (int) $db->subscriptions['dev-android']['failed_attempts'] );

		// Several new notices within the same bad moment are one answer, not three.
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 410 );
		foreach ( array( 1, 2, 3 ) as $_ ) {
			Web_Push::queue_new_message();
			Web_Push::queue_inbox_updates( array( 'p-1' ) );
			Web_Push::deliver_pending_messages();
			Web_Push::deliver_pending_inbox();
		}
		self::assertSame( 1, (int) $db->subscriptions['dev-android']['failed_attempts'] );
		self::runRetry( 'message', 2 );
		self::assertArrayHasKey( 'dev-android', $db->subscriptions );
		self::runRetry( 'message', 3 );
		self::assertArrayNotHasKey( 'dev-android', $db->subscriptions );
	}

	public function test_the_test_button_says_at_once_that_a_google_address_is_gone(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-chrome', 'p-1', array(), 'https://fcm.googleapis.com/fcm/send/dev-chrome' );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 410 );
		try {
			Web_Push::send_test( 'dev-chrome' );
			self::fail( 'A dead address must not look like a passing fault.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'web_push_subscription_gone', $error->error_code() );
		}
		self::assertFalse( Web_Push::status_for_device( 'dev-chrome' )['subscribed'], 'The page shows that notifications are off and offers to turn them on.' );
	}

	public function test_retries_keep_to_their_own_kind_and_are_found_again_when_their_event_is_lost(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-down', 'p-1' );
		self::seed( $db, 'dev-overseer', 'p-2' );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 503 );
		Web_Push::queue_new_message();
		$db->subscriptions['dev-overseer']['message_pending'] = 0;
		Web_Push::deliver_pending_messages();

		// A request alert that is being held back on purpose is not sent early by the message's retry.
		Web_Push::queue_inbox_updates( array( 'p-2' ), 120 );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		$GLOBALS['clm_test_http']['calls']    = array();
		self::runRetry( 'message', 2 );
		self::assertSame( array( 'https://web.push.apple.com/dev-down' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );
		self::assertSame( 1, (int) $db->subscriptions['dev-overseer']['inbox_pending'] );

		// A retry whose event was cleared with the site's other events is sent by the hourly job.
		$db->subscriptions['dev-overseer']['inbox_pending'] = 0;
		$db->subscriptions['dev-down']['message_pending']   = 3;
		$GLOBALS['clm_test_scheduled'][ clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 3 ) ) ] = time() + 200;
		$GLOBALS['clm_test_http']['calls'] = array();
		Web_Push::run_hourly_job();
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'], 'Its event is still queued.' );
		unset( $GLOBALS['clm_test_scheduled'][ clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 3 ) ) ] );
		Web_Push::run_hourly_job();
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-down']['message_pending'] );

		// What an event could carry besides a kind and a try does nothing.
		$db->subscriptions['dev-down']['message_pending'] = 1;
		foreach ( array( array( 'message', 1 ), array( 'message', 4 ), array( 'assignment', 2 ), array( '', 0 ) ) as $odd ) {
			Web_Push::run_retry_delivery( ...$odd );
		}
		Web_Push::run_retry_delivery();
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
	}

	public function test_a_retry_that_runs_out_of_time_asks_for_the_same_try_again(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1', array( 'inbox_pending' => 2 ) );
		$GLOBALS['clm_test_single_events'] = array();
		Web_Push::run_retry_delivery( 'inbox', 2, microtime( true ) - 1 );
		self::assertSame( array( clm_test_event_key( Web_Push::RETRY_HOOK, array( 'inbox', 2 ) ) ), $GLOBALS['clm_test_single_events'] );
		self::assertSame( 2, (int) $db->subscriptions['dev-a']['inbox_pending'] );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
	}

	public function test_nobody_is_alerted_about_an_inbox_they_have_read_meanwhile(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-read', 'p-1' );
		self::seed( $db, 'dev-unread', 'p-2' );
		$db->unread = array( 'p-1', 'p-2' );
		Web_Push::queue_inbox_updates( array( 'p-1', 'p-2' ) );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 503 );
		Web_Push::run_inbox_delivery();
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );

		// One of them opens the app and reads it before the second try.
		$db->unread                           = array( 'p-2' );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		$GLOBALS['clm_test_http']['calls']    = array();
		self::runRetry( 'inbox', 2 );
		self::assertSame( array( 'https://web.push.apple.com/dev-unread' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );
		self::assertSame( 0, (int) $db->subscriptions['dev-read']['inbox_pending'] );

		// The same for a first try that was held back, when its event runs and in the hourly job.
		foreach ( array( 'run_inbox_delivery', 'run_hourly_job' ) as $pass ) {
			Web_Push::queue_inbox_updates( array( 'p-1', 'p-2' ), 120 );
			unset( $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
			$GLOBALS['clm_test_http']['calls'] = array();
			Web_Push::$pass();
			self::assertSame( array( 'https://web.push.apple.com/dev-unread' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ), $pass );
		}
	}

	public function test_a_message_is_not_announced_on_the_senders_own_administrator_devices(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seedAdministrator( $db, 'dev-sender', 7, 'p-1' );
		self::seedAdministrator( $db, 'dev-sender-tablet', 7, 'p-1' );
		self::seedAdministrator( $db, 'dev-colleague', 8, 'p-2' );
		self::seed( $db, 'dev-sender-publisher', 'p-1' );
		Web_Push::queue_new_message( 7 );
		self::assertSame(
			array(
				'dev-sender'           => 0,
				'dev-sender-tablet'    => 0,
				'dev-colleague'        => 1,
				'dev-sender-publisher' => 1,
			),
			array_map( static fn( array $row ): int => (int) $row['message_pending'], $db->subscriptions )
		);
	}

	public function test_a_notice_that_fails_later_keeps_its_own_wait_before_each_try(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		$second = clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 2 ) );
		$third  = clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 3 ) );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 503 );

		// An earlier notice's second and third try are almost due when a new one fails for the first time.
		$db->subscriptions['dev-b']['message_pending'] = 3;
		$GLOBALS['clm_test_scheduled'][ $second ]      = time() + 5;
		$GLOBALS['clm_test_scheduled'][ $third ]       = time() + 10;
		$db->subscriptions['dev-a']['message_pending'] = 1;
		Web_Push::deliver_pending_messages();
		self::assertGreaterThanOrEqual( time() + 59, $GLOBALS['clm_test_scheduled'][ $second ] );

		// WP-Cron collected both events before it ran the first. The second try fails and puts the third off, which then does nothing yet.
		unset( $GLOBALS['clm_test_scheduled'][ $second ] );
		Web_Push::run_retry_delivery( 'message', 2 );
		self::assertGreaterThanOrEqual( time() + 299, $GLOBALS['clm_test_scheduled'][ $third ] );
		$GLOBALS['clm_test_http']['calls'] = array();
		Web_Push::run_retry_delivery( 'message', 3 );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 3, (int) $db->subscriptions['dev-a']['message_pending'] );

		self::runRetry( 'message', 3 );
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );
	}

	public function test_the_list_of_scheduled_events_is_read_again_before_a_long_request_changes_it(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1', array( 'message_pending' => 1 ) );
		$GLOBALS['clm_test_http']['response'] = static function (): array {
			$GLOBALS['clm_test_cache_deletes'] = array();
			return self::httpAnswer( 503 );
		};
		Web_Push::deliver_pending_messages();
		self::assertContains( 'options:cron', $GLOBALS['clm_test_cache_deletes'] );
		self::assertContains( 'options:alloptions', $GLOBALS['clm_test_cache_deletes'] );
	}

	/** @return array<string, array{0: bool}> */
	public static function objectCaches(): array {
		return array(
			'no external object cache' => array( false ),
			'external object cache'    => array( true ),
		);
	}

	#[DataProvider( 'objectCaches' )]
	public function test_events_other_requests_queued_during_a_long_request_are_kept( bool $external ): void {
		wp_using_ext_object_cache( $external );
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1', array( 'message_pending' => 1 ) );
		$retry = clm_test_event_key( Web_Push::RETRY_HOOK, array( 'message', 2 ) );
		$soon  = time() + 60;

		// This request has read the list. While it sends, others queue two events and WP-Cron runs one.
		$GLOBALS['clm_test_scheduled']['other_plugin_done'] = $soon;
		$GLOBALS['clm_test_site_events']                    = $GLOBALS['clm_test_scheduled'];
		$GLOBALS['clm_test_http']['response']               = static function () use ( $soon ): array {
			$GLOBALS['clm_test_site_events'][ Web_Push::INBOX_HOOK ] = $soon;
			$GLOBALS['clm_test_site_events']['other_plugin_job']     = $soon;
			unset( $GLOBALS['clm_test_site_events']['other_plugin_done'] );
			return self::httpAnswer( 503 );
		};
		Web_Push::deliver_pending_messages();
		$events = $GLOBALS['clm_test_site_events'];
		self::assertArrayHasKey( $retry, $events );
		self::assertSame( $soon, $events[ Web_Push::INBOX_HOOK ] ?? null, 'Another request\'s alert must stay queued.' );
		self::assertSame( $soon, $events['other_plugin_job'] ?? null, 'Another plugin\'s job must stay queued.' );
		self::assertArrayNotHasKey( 'other_plugin_done', $events, 'An event that has run must not come back.' );

		// The same when the time is up and the rest is left to WP-Cron.
		self::seed( $db, 'dev-b', 'p-2', array( 'message_pending' => 1 ) );
		$GLOBALS['clm_test_site_events']['other_plugin_late_job'] = $soon;
		Web_Push::deliver_pending_messages( microtime( true ) - 1.0 );
		$events = $GLOBALS['clm_test_site_events'];
		self::assertArrayHasKey( Web_Push::MESSAGE_HOOK, $events );
		self::assertArrayHasKey( $retry, $events );
		self::assertSame( $soon, $events[ Web_Push::INBOX_HOOK ] ?? null );
		self::assertSame( $soon, $events['other_plugin_late_job'] ?? null );
	}

	public function test_site_health_is_not_green_when_the_push_services_refuse_everything(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 403 );
		for ( $message = 0; $message < 3; $message++ ) {
			Web_Push::queue_new_message();
			Web_Push::deliver_pending_messages();
		}
		self::assertSame( array(), $db->subscriptions );
		self::assertSame(
			array(
				'sent'    => 0,
				'failed'  => 6,
				'removed' => 2,
				'lost'    => 0,
			),
			Web_Push::delivery_stats()
		);
		$health = \CLM\OverseerSuite\Security_Hardening::test_push_delivery();
		self::assertSame( 'recommended', $health['status'] );
		self::assertStringContainsString( 'could not be sent', $health['label'] );

		// A phone that fails now and then does not make it a problem.
		$GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ] = array(
			'2026-12-20' => array(
				'sent'   => 33,
				'failed' => 3,
			),
		);
		$health = \CLM\OverseerSuite\Security_Hardening::test_push_delivery();
		self::assertSame( 'good', $health['status'] );
		self::assertStringContainsString( 'are being accepted', $health['label'] );
	}

	public function test_every_notice_asks_for_prompt_delivery(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		Web_Push::queue_new_message();
		Web_Push::deliver_pending_messages();
		self::assertSame( 'high', $GLOBALS['clm_test_http']['calls'][0]['args']['headers']['Urgency'] );
	}

	#[RunInSeparateProcess]
	public function test_notices_go_out_once_the_senders_answer_has_been_handed_over(): void {
		eval( 'function fastcgi_finish_request(): bool { ++$GLOBALS["clm_test_finished"]; return $GLOBALS["clm_test_can_finish"]; }' );
		$GLOBALS['clm_test_finished']         = 0;
		$GLOBALS['clm_test_can_finish']       = true;
		$GLOBALS['clm_test_actions']['shutdown'] = array();
		$db                                   = new WebPushFakeWpdb();
		$GLOBALS['wpdb']                      = $db;
		self::seed( $db, 'dev-a', 'p-1' );

		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'], 'Nothing is sent before the answer.' );
		$callbacks = array_merge( ...array_values( $GLOBALS['clm_test_actions']['shutdown'] ) );
		self::assertCount( 1, $callbacks, 'Two notices in one request share one pass.' );
		self::assertSame( array( PHP_INT_MAX ), array_keys( $GLOBALS['clm_test_actions']['shutdown'] ) );

		Web_Push::run_after_response();
		self::assertSame( 1, $GLOBALS['clm_test_finished'] );
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );

		// The queued WP-Cron events find nothing left to send.
		Web_Push::run_message_delivery();
		Web_Push::run_inbox_delivery();
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );

		// A request alert held back on purpose is not sent early by a congregation message.
		$GLOBALS['clm_test_actions']['shutdown'] = array();
		unset( $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		Web_Push::queue_inbox_updates( array( 'p-1' ), 120 );
		self::assertSame( array(), $GLOBALS['clm_test_actions']['shutdown'] );
		Web_Push::queue_new_message();
		Web_Push::run_after_response();
		self::assertCount( 3, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['inbox_pending'] );
		Web_Push::run_hourly_job();
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['inbox_pending'], 'Nor by the hourly job.' );

		// What an outage leaves behind waits for its retry, not for the next thing somebody saves.
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 503 );
		Web_Push::queue_new_message();
		Web_Push::run_after_response();
		Web_Push::run_message_delivery();
		Web_Push::run_after_response();
		self::assertCount( 4, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 2, (int) $db->subscriptions['dev-a']['message_pending'] );

		// WP-Cron itself never waits for a shutdown.
		$GLOBALS['clm_test_actions']['shutdown'] = array();
		$GLOBALS['clm_test_doing_cron']          = true;
		Web_Push::queue_new_message();
		self::assertSame( array(), $GLOBALS['clm_test_actions']['shutdown'] );
	}

	public function test_the_vapid_pair_is_created_once_and_a_saved_pair_is_never_replaced(): void {
		$db                                 = new WebPushFakeWpdb();
		$GLOBALS['wpdb']                    = $db;
		$GLOBALS['clm_test_option_updates'] = array();

		$first = Web_Push::vapid_public_key();
		self::assertSame( 65, strlen( Web_Push::base64url_decode_strict( $first ) ) );
		self::assertCount( 1, array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'GET_LOCK' ) ), 'The pair is created under a lock.' );
		self::assertSame( array( Web_Push::VAPID_OPTION ), array_column( $GLOBALS['clm_test_option_adds'], 0 ) );
		self::assertSame( array(), $GLOBALS['clm_test_option_updates'], 'The saved pair is added, never overwritten.' );
		self::assertSame( $first, Web_Push::vapid_public_key() );
		$saved = $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ];

		// Another request saved its pair while this one waited: this request still thinks there is none.
		unset( $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] );
		$db->optionRows[ Web_Push::VAPID_OPTION ] = serialize( $saved );
		$GLOBALS['clm_test_option_adds']          = array();
		self::assertSame( $first, Web_Push::vapid_public_key() );

		// The saved pair cannot be read just now, or the lock is busy: no new pair is made.
		$db->optionReadFails = true;
		self::assertVapidUnavailable();
		$db->optionReadFails = false;
		$db->optionRows      = array();
		$db->lockAvailable   = false;
		self::assertVapidUnavailable();
		$db->lockAvailable = true;

		// A saved pair that is damaged stays as it is: a new one would strand every subscribed device.
		foreach ( array(
			array(
				'public_key'  => $saved['public_key'],
				'private_key' => 'not-a-ciphertext',
			),
			'broken',
		) as $damaged ) {
			$GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] = $damaged;
			self::assertVapidUnavailable();
			self::assertSame( $damaged, $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] );
		}
		self::assertSame( array(), $GLOBALS['clm_test_option_adds'] );
		self::assertSame( array(), $GLOBALS['clm_test_option_updates'] );
	}

	public function test_a_refused_subscription_is_removed_after_three_refusals_but_an_outage_never_counts(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		self::seed( $db, 'dev-c', 'p-3', array( 'subscription_ciphertext' => 'not-a-ciphertext' ) );

		// The push service refuses the subscription (made for another server key, say).
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 403 );
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-a'], 'message' ) );
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['failed_attempts'] );
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-a'], 'assignment' ) );
		self::assertSame( 2, (int) $db->subscriptions['dev-a']['failed_attempts'] );
		self::assertSame( 'gone', Web_Push::send_to_subscription_row( $db->subscriptions['dev-a'], 'message' ) );
		self::assertArrayNotHasKey( 'dev-a', $db->subscriptions, 'The card on that device now says notifications are off.' );

		// A timeout or a push-service outage is not the subscription's fault.
		foreach ( array( new WP_Error( 'http_request_failed', 'Timed out.' ), self::httpAnswer( 500 ), self::httpAnswer( 429 ) ) as $answer ) {
			$GLOBALS['clm_test_http']['response'] = $answer;
			self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-b'], 'message' ) );
			self::assertSame( 0, (int) $db->subscriptions['dev-b']['failed_attempts'] );
		}

		// One refusal is forgotten when the next notice is accepted.
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 400 );
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-b'], 'message' ) );
		self::assertSame( 1, (int) $db->subscriptions['dev-b']['failed_attempts'] );
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		self::assertSame( 'sent', Web_Push::send_to_subscription_row( $db->subscriptions['dev-b'], 'message' ) );
		self::assertSame( 0, (int) $db->subscriptions['dev-b']['failed_attempts'] );

		// A saved subscription this site can no longer read is counted the same way, without contacting anyone.
		$GLOBALS['clm_test_http']['calls'] = array();
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-c'], 'message' ) );
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-c'], 'message' ) );
		self::assertSame( 'gone', Web_Push::send_to_subscription_row( $db->subscriptions['dev-c'], 'message' ) );
		self::assertArrayNotHasKey( 'dev-c', $db->subscriptions );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
	}

	public function test_reminders_follow_a_support_roles_meeting_and_reach_every_assigned_device(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$today           = self::seedMidweekDutyToday( $db );
		// More than one batch of devices whose owners have nothing on, all changed more recently than the two that matter.
		for ( $index = 0; $index < 120; $index++ ) {
			self::seed( $db, sprintf( 'dev-%03d', $index ), 'p-free-' . $index, array( 'updated_at' => '2026-06-01 10:00:00' ) );
		}
		self::seed( $db, 'dev-midweek', 'p-midweek', array( 'updated_at' => '2026-01-01 10:00:00' ) );
		self::seed( $db, 'dev-weekend', 'p-weekend', array( 'updated_at' => '2026-01-01 10:00:00' ) );

		self::assertSame( 1, Web_Push::send_due_assignment_reminders() );
		self::assertSame( array( 'https://web.push.apple.com/dev-midweek' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );
		self::assertSame( $today, $db->subscriptions['dev-midweek']['last_assignment_reminder_date'] );
		self::assertSame( '2026-01-01 10:00:00', $db->subscriptions['dev-midweek']['updated_at'], 'A reminder does not count as a change to the subscription.' );
		self::assertNull( $db->subscriptions['dev-weekend']['last_assignment_reminder_date'], 'A weekend-only role gets no reminder for the midweek meeting.' );

		// The next hourly pass reminds nobody twice.
		self::assertSame( 0, Web_Push::send_due_assignment_reminders() );
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
	}

	public function test_ssrf_validation_rejects_endpoints_before_dispatch(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-safe', 'p-1' );
		self::seed( $db, 'dev-ssrf', 'p-2' );

		$GLOBALS['clm_test_http_validate_url'] = static function ( string $url ): string|false {
			return str_contains( $url, 'dev-ssrf' ) ? false : $url;
		};

		// Single send rejects SSRF-blocked URL without contacting the host or penalizing the subscription.
		self::assertSame( 'failed', Web_Push::send_to_subscription_row( $db->subscriptions['dev-ssrf'], 'test' ) );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-ssrf']['failed_attempts'] );

		// Batch delivery skips SSRF-blocked URL while still delivering the safe subscription in the same chunk.
		Web_Push::queue_new_message();
		self::assertSame( 1, Web_Push::deliver_pending_messages() );
		self::assertSame(
			array( 'https://web.push.apple.com/dev-safe' ),
			array_column( $GLOBALS['clm_test_http']['calls'], 'url' )
		);
		self::assertSame( 0, (int) $db->subscriptions['dev-ssrf']['failed_attempts'] );
		self::assertArrayHasKey( 'dev-ssrf', $db->subscriptions );
	}

	public function test_batch_delivery_batches_404_410_three_strike_refusals_and_resets(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-ok-reset', 'p-1', array( 'failed_attempts' => 2 ) );
		self::seed( $db, 'dev-404', 'p-2' );
		self::seed( $db, 'dev-410', 'p-3' );
		self::seed( $db, 'dev-403-strike1', 'p-4', array( 'failed_attempts' => 0 ) );
		self::seed( $db, 'dev-401-strike3', 'p-5', array( 'failed_attempts' => 2 ) );
		self::seed(
			$db,
			'dev-corrupt-strike3',
			'p-6',
			array(
				'failed_attempts'         => 2,
				'subscription_ciphertext' => 'not-valid',
			)
		);
		self::seed( $db, 'dev-429', 'p-7' );
		self::seed( $db, 'dev-500', 'p-8' );
		self::seed( $db, 'dev-timeout', 'p-9' );

		$GLOBALS['clm_test_http']['response'] = static function ( string $url ): array|WP_Error {
			if ( str_contains( $url, 'dev-404' ) ) {
				return self::httpAnswer( 404 );
			}
			if ( str_contains( $url, 'dev-410' ) ) {
				return self::httpAnswer( 410 );
			}
			if ( str_contains( $url, 'dev-403-strike1' ) ) {
				return self::httpAnswer( 403 );
			}
			if ( str_contains( $url, 'dev-401-strike3' ) ) {
				return self::httpAnswer( 401 );
			}
			if ( str_contains( $url, 'dev-429' ) ) {
				return self::httpAnswer( 429 );
			}
			if ( str_contains( $url, 'dev-500' ) ) {
				return self::httpAnswer( 500 );
			}
			if ( str_contains( $url, 'dev-timeout' ) ) {
				return new WP_Error( 'http_request_failed', 'Timed out.' );
			}
			return self::httpAnswer( 201 );
		};

		Web_Push::queue_new_message();
		$db->queries = array();
		self::assertSame( 1, Web_Push::deliver_pending_messages() );

		// Accepted device with prior refusals had failed_attempts reset to 0.
		self::assertSame( 0, (int) $db->subscriptions['dev-ok-reset']['failed_attempts'] );
		// 404, 410, 3rd HTTP refusal, and 3rd unreadable ciphertext were all deleted in one batched DELETE.
		self::assertArrayNotHasKey( 'dev-404', $db->subscriptions );
		self::assertArrayNotHasKey( 'dev-410', $db->subscriptions );
		self::assertArrayNotHasKey( 'dev-401-strike3', $db->subscriptions );
		self::assertArrayNotHasKey( 'dev-corrupt-strike3', $db->subscriptions );
		// 1st refusal incremented to 1.
		self::assertSame( 1, (int) $db->subscriptions['dev-403-strike1']['failed_attempts'] );
		// 429, 500, and timeout incurred zero penalty.
		self::assertSame( 0, (int) $db->subscriptions['dev-429']['failed_attempts'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-500']['failed_attempts'] );
		self::assertSame( 0, (int) $db->subscriptions['dev-timeout']['failed_attempts'] );

		$batchDeletes = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'DELETE FROM' ) && str_contains( $q, 'device_id IN (' ) ) );
		self::assertCount( 1, $batchDeletes, 'Gone and three-strike devices should be deleted in one batched query per chunk.' );
		$batchClaims = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'SET message_pending = 0 WHERE device_id IN (' ) ) );
		self::assertCount( 1, $batchClaims, 'All 9 devices should be claimed in one batched UPDATE under the advisory lock.' );
	}

	public function test_vapid_jwt_is_reused_per_origin_within_a_pass_and_key_cache_invalidates_on_rotation(): void {
		$db                               = new WebPushFakeWpdb();
		$GLOBALS['wpdb']                  = $db;
		$db->devices['dev-apple-1']       = array(
			'participant_id'     => 'p-1',
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		$db->subscriptions['dev-apple-1'] = self::subscriptionRow( 'dev-apple-1', 'https://web.push.apple.com/sub-1' );
		$db->devices['dev-apple-2']       = array(
			'participant_id'     => 'p-2',
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		$db->subscriptions['dev-apple-2'] = self::subscriptionRow( 'dev-apple-2', 'https://web.push.apple.com/sub-2' );
		$db->devices['dev-fcm-1']         = array(
			'participant_id'     => 'p-3',
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		$db->subscriptions['dev-fcm-1']   = self::subscriptionRow( 'dev-fcm-1', 'https://fcm.googleapis.com/fcm/send/sub-3' );

		Web_Push::queue_new_message();
		self::assertSame( 3, Web_Push::deliver_pending_messages() );
		self::assertCount( 3, $GLOBALS['clm_test_http']['calls'] );

		$authByUrl = array();
		foreach ( $GLOBALS['clm_test_http']['calls'] as $call ) {
			$authByUrl[ $call['url'] ] = $call['args']['headers']['Authorization'];
		}
		// ECDSA signing is randomized per call, so identical Authorization headers prove per-origin JWT reuse.
		self::assertSame(
			$authByUrl['https://web.push.apple.com/sub-1'],
			$authByUrl['https://web.push.apple.com/sub-2'],
			'Subscriptions sharing one push origin should reuse the same signed VAPID JWT within a pass.'
		);
		self::assertNotSame(
			$authByUrl['https://web.push.apple.com/sub-1'],
			$authByUrl['https://fcm.googleapis.com/fcm/send/sub-3'],
			'Different push origins must sign distinct JWTs for their own aud claim.'
		);

		// Replacing the stored VAPID option ciphertext invalidates the static unlocked VAPID key cache.
		$originalPublic = Web_Push::vapid_public_key();
		unset( $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] );
		$rotatedPublic = Web_Push::vapid_public_key();
		self::assertNotSame( $originalPublic, $rotatedPublic );
	}

	public function test_shared_deadline_truncates_between_chunks_and_reschedules_remaining_work(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		for ( $index = 0; $index < 15; $index++ ) {
			self::seed( $db, sprintf( 'dev-%02d', $index ), 'p-' . $index );
		}
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-0', 'p-1' ) );
		$GLOBALS['clm_test_single_events'] = array();
		unset( $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ], $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );

		// A clock the test owns: every push service answer takes 3 seconds, so the first chunk of 10 uses up the 20 seconds.
		$clock = 1000.0;
		Web_Push::set_clock_for_tests(
			static function () use ( &$clock ): float {
				return $clock;
			}
		);
		$deadline                             = $clock + Web_Push::BATCH_BUDGET;
		$GLOBALS['clm_test_http']['response'] = static function () use ( &$clock ): array {
			$clock += 3.0;
			return self::httpAnswer( 201 );
		};

		// Only the first micro-batch (10 devices) is claimed and sent; the remaining 5 stay pending and MESSAGE_HOOK is rescheduled.
		self::assertSame( 10, Web_Push::deliver_pending_messages( $deadline ) );
		self::assertCount( 10, $GLOBALS['clm_test_http']['calls'] );
		$stillPendingMessages = array_filter( $db->subscriptions, static fn( array $r ): bool => 1 === (int) $r['message_pending'] );
		self::assertCount( 5, $stillPendingMessages, 'Unprocessed chunk must remain pending when the deadline expires.' );
		self::assertContains( Web_Push::MESSAGE_HOOK, $GLOBALS['clm_test_single_events'] );

		// Passing the same exhausted shared deadline to inbox delivery sends nothing, leaves inbox rows pending, and reschedules INBOX_HOOK.
		self::assertSame( 0, Web_Push::deliver_pending_inbox( $deadline ) );
		self::assertCount( 10, $GLOBALS['clm_test_http']['calls'] );
		$stillPendingInbox = array_filter( $db->subscriptions, static fn( array $r ): bool => 1 === (int) $r['inbox_pending'] );
		self::assertCount( 2, $stillPendingInbox );
		self::assertContains( Web_Push::INBOX_HOOK, $GLOBALS['clm_test_single_events'] );

		// With time left on the clock the same call sends them.
		$clock = 1000.0;
		self::assertSame( 2, Web_Push::deliver_pending_inbox( $deadline ) );
	}

	public function test_hourly_job_keeps_time_for_assignment_reminders_when_notices_use_up_their_budget(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$today           = self::seedMidweekDutyToday( $db );
		for ( $index = 0; $index < 15; $index++ ) {
			self::seed( $db, sprintf( 'dev-%02d', $index ), 'p-free-' . $index );
		}
		self::seed( $db, 'dev-midweek', 'p-midweek' );
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-free-0' ) );
		$GLOBALS['clm_test_single_events'] = array();
		unset( $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ], $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );

		// Slow push services: 3 seconds per answer, so the first chunk of message notices uses up the notices' 20 seconds.
		$clock = 5000.0;
		Web_Push::set_clock_for_tests(
			static function () use ( &$clock ): float {
				return $clock;
			}
		);
		$GLOBALS['clm_test_http']['response'] = static function () use ( &$clock ): array {
			$clock += 3.0;
			return self::httpAnswer( 201 );
		};

		Web_Push::run_hourly_job();

		// Ten message notices went out; the other six and the inbox notice wait for their own WP-Cron events.
		self::assertCount( 6, array_filter( $db->subscriptions, static fn( array $r ): bool => 1 === (int) $r['message_pending'] ) );
		self::assertCount( 1, array_filter( $db->subscriptions, static fn( array $r ): bool => 1 === (int) $r['inbox_pending'] ) );
		self::assertContains( Web_Push::MESSAGE_HOOK, $GLOBALS['clm_test_single_events'] );
		self::assertContains( Web_Push::INBOX_HOOK, $GLOBALS['clm_test_single_events'] );

		// The reminder still goes out: nothing reschedules reminders, so the backlog must not take their time.
		self::assertCount( 11, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 'https://web.push.apple.com/dev-midweek', $GLOBALS['clm_test_http']['calls'][10]['url'] );
		self::assertSame( $today, $db->subscriptions['dev-midweek']['last_assignment_reminder_date'] );
	}

	#[RunInSeparateProcess]
	public function test_concurrent_batch_dispatch_uses_requests_multiple_in_chunks_of_ten(): void {
		self::defineTestRequestsStub();

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		for ( $index = 0; $index < 23; $index++ ) {
			self::seed( $db, sprintf( 'dev-%02d', $index ), 'p-' . $index );
		}

		$capturedBatches                       = array();
		$GLOBALS['clm_test_requests_multiple'] = static function ( array $requests, array $options ) use ( &$capturedBatches ): array {
			$capturedBatches[] = array(
				'count'      => count( $requests ),
				'options'    => $options,
				'types'      => array_values( array_unique( array_column( $requests, 'type' ) ) ),
				'useragents' => array_values( array_unique( array_map( static fn( array $request ): string => (string) ( $request['options']['useragent'] ?? '' ), $requests ) ) ),
			);
			$responses         = array();
			foreach ( array_keys( $requests ) as $key ) {
				$resp              = new \WpOrg\Requests\Response();
				$resp->status_code = 201;
				$responses[ $key ] = $resp;
			}
			return $responses;
		};

		Web_Push::queue_new_message();
		self::assertSame( 23, Web_Push::deliver_pending_messages() );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'], 'Concurrent path should dispatch via Requests::request_multiple instead of wp_safe_remote_post.' );
		self::assertCount( 3, $capturedBatches, '23 subscriptions should dispatch in chunks of 10, 10, and 3.' );
		self::assertSame( array( 10, 10, 3 ), array_column( $capturedBatches, 'count' ) );
		foreach ( $capturedBatches as $batch ) {
			self::assertSame( 3, $batch['options']['timeout'] );
			self::assertFalse( $batch['options']['follow_redirects'] );
			self::assertSame( array( 'POST' ), $batch['types'] );
			// The same TLS checks and User-Agent the WordPress HTTP API would use.
			self::assertNotFalse( $batch['options']['verify'] );
			self::assertTrue( $batch['options']['verifyname'] );
			self::assertSame( array( 'WordPress/Test Site; Test Site' ), $batch['useragents'] );
		}
	}

	#[RunInSeparateProcess]
	public function test_concurrent_dispatch_counts_a_request_that_comes_back_as_an_exception_as_failed(): void {
		self::defineTestRequestsStub();

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-broken', 'p-2' );
		self::seed( $db, 'dev-c', 'p-3' );

		// Requests puts an exception object in place of the response of a request that failed on its own.
		$GLOBALS['clm_test_requests_multiple'] = static function ( array $requests ): array {
			$responses = array();
			foreach ( $requests as $key => $request ) {
				if ( str_contains( (string) $request['url'], 'dev-broken' ) ) {
					$responses[ $key ] = new \WpOrg\Requests\Exception( 'cURL error 28: Operation timed out' );
					continue;
				}
				$resp              = new \WpOrg\Requests\Response();
				$resp->status_code = 201;
				$responses[ $key ] = $resp;
			}
			return $responses;
		};

		Web_Push::queue_new_message();
		self::assertSame( 2, Web_Push::deliver_pending_messages() );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'], 'A failed request is not sent again another way.' );
		self::assertArrayHasKey( 'dev-broken', $db->subscriptions, 'A transport failure is not a refusal.' );
		self::assertSame( 0, (int) $db->subscriptions['dev-broken']['failed_attempts'] );
	}

	#[RunInSeparateProcess]
	public function test_concurrent_dispatch_never_sends_a_chunk_again_once_it_may_have_started(): void {
		self::defineTestRequestsStub();

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		$errors = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $category ) use ( &$errors ): void {
				$errors[] = $category;
			}
		);

		// A failure after the requests may have left: the chunk counts as failed and nothing is sent a second time.
		$multipleCalls                         = 0;
		$GLOBALS['clm_test_requests_multiple'] = static function () use ( &$multipleCalls ): array {
			++$multipleCalls;
			throw new \RuntimeException( 'Broke while reading the answers.' );
		};
		Web_Push::queue_new_message();
		self::assertSame( 0, Web_Push::deliver_pending_messages() );
		self::assertSame( 1, $multipleCalls );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'], 'The chunk must not be sent again through wp_safe_remote_post.' );
		self::assertContains( 'web_push_concurrent_dispatch', $errors );
		self::assertCount( 2, $db->subscriptions );
		self::assertSame( array( 0, 0 ), array_map( 'intval', array_column( $db->subscriptions, 'failed_attempts' ) ) );

		// Requests refusing its arguments happens before any connection, so that chunk still goes out one request at a time.
		$GLOBALS['clm_test_requests_multiple'] = static function (): array {
			throw new \WpOrg\Requests\Exception\InvalidArgument( 'Argument #1 ($requests) must be of type array.' );
		};
		Web_Push::queue_new_message();
		self::assertSame( 2, Web_Push::deliver_pending_messages() );
		self::assertSame(
			array( 'https://web.push.apple.com/dev-a', 'https://web.push.apple.com/dev-b' ),
			array_column( $GLOBALS['clm_test_http']['calls'], 'url' )
		);
	}

	#[RunInSeparateProcess]
	public function test_sites_with_a_proxy_or_a_request_filter_keep_the_wordpress_http_api(): void {
		self::defineTestRequestsStub();

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		$multipleCalls                         = 0;
		$GLOBALS['clm_test_requests_multiple'] = static function ( array $requests ) use ( &$multipleCalls ): array {
			++$multipleCalls;
			$responses = array();
			foreach ( array_keys( $requests ) as $key ) {
				$resp              = new \WpOrg\Requests\Response();
				$resp->status_code = 201;
				$responses[ $key ] = $resp;
			}
			return $responses;
		};
		$deliver                               = static function () use ( &$multipleCalls ): array {
			$multipleCalls                     = 0;
			$GLOBALS['clm_test_http']['calls'] = array();
			Web_Push::queue_new_message();
			self::assertSame( 2, Web_Push::deliver_pending_messages() );
			return array( $multipleCalls, count( $GLOBALS['clm_test_http']['calls'] ) );
		};

		// Nothing in the way: one concurrent chunk, no WordPress HTTP API calls.
		self::assertSame( array( 1, 0 ), $deliver() );

		// A WordPress HTTP proxy: request_multiple() would connect directly, so every request goes through WordPress.
		$GLOBALS['clm_test_http_proxy_enabled'] = true;
		self::assertSame( array( 0, 2 ), $deliver() );
		$GLOBALS['clm_test_http_proxy_enabled'] = false;
		self::assertSame( array( 1, 0 ), $deliver() );

		// A pre_http_request filter (a request blocker, logger or mock) only sees WordPress HTTP API requests.
		add_filter( 'pre_http_request', static fn( mixed $pre ): mixed => $pre );
		self::assertSame( array( 0, 2 ), $deliver() );
		unset( $GLOBALS['clm_test_filters']['pre_http_request'] );
		self::assertSame( array( 1, 0 ), $deliver() );

		// TLS verification turned off for WordPress: this class never turns it off itself, so WordPress sends.
		add_filter( 'https_ssl_verify', static fn(): bool => false );
		self::assertSame( array( 0, 2 ), $deliver() );
		unset( $GLOBALS['clm_test_filters']['https_ssl_verify'] );
		self::assertSame( array( 1, 0 ), $deliver() );
	}

	#[RunInSeparateProcess]
	public function test_sites_that_block_external_requests_keep_the_wordpress_http_api(): void {
		self::defineTestRequestsStub();
		define( 'WP_HTTP_BLOCK_EXTERNAL', true );

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		$multipleCalls                         = 0;
		$GLOBALS['clm_test_requests_multiple'] = static function () use ( &$multipleCalls ): array {
			++$multipleCalls;
			return array();
		};

		Web_Push::queue_new_message();
		self::assertSame( 1, Web_Push::deliver_pending_messages() );
		self::assertSame( 0, $multipleCalls, 'WP_HTTP_BLOCK_EXTERNAL is only enforced by the WordPress HTTP API.' );
		self::assertSame( array( 'https://web.push.apple.com/dev-a' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );
	}

	public function test_documents_describe_how_background_notices_are_sent(): void {
		$root     = dirname( __DIR__ );
		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PRIVACY-SECURITY.md' ) );
		$web_app  = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PARTICIPANT-WEB-APP.md' ) );
		foreach ( array( $security, $web_app ) as $document ) {
			self::assertStringContainsString( '`WpOrg\Requests\Requests::request_multiple()`', $document );
			self::assertStringContainsString( '`wp_http_validate_url()`', $document );
			self::assertStringContainsString( 'at most 10 at a time', $document );
			self::assertStringContainsString( '`WP_HTTP_BLOCK_EXTERNAL`', $document );
			self::assertStringContainsString( '`pre_http_request`', $document );
			self::assertStringContainsString( 'share one 20-second budget', $document );
		}
		self::assertStringNotContainsString( 'directly via `wp_safe_remote_post`', $security );
		self::assertStringNotContainsString( 'over `wp_safe_remote_post` with no third-party', $web_app );
	}

	/** Load lightweight WpOrg\Requests and WP_HTTP_Proxy stubs inside an isolated PHPUnit process. */
	private static function defineTestRequestsStub(): void {
		if ( ! class_exists( '\WpOrg\Requests\Response', false ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated unit-test class stub inside RunInSeparateProcess.
			eval(
				'namespace WpOrg\Requests\Exception {
					final class InvalidArgument extends \InvalidArgumentException {}
				}
				namespace WpOrg\Requests {
					class Exception extends \Exception {}
					final class Response {
						public int|bool $status_code = false;
					}
					final class Requests {
						/** @param array<string,mixed> $requests @param array<string,mixed> $options @return array<string,mixed> */
						public static function request_multiple( array $requests, array $options = array() ): array {
							$handler = $GLOBALS["clm_test_requests_multiple"] ?? null;
							return is_callable( $handler ) ? $handler( $requests, $options ) : array();
						}
					}
				}
				namespace {
					final class WP_HTTP_Proxy {
						public function is_enabled(): bool {
							return true === ( $GLOBALS["clm_test_http_proxy_enabled"] ?? false );
						}
					}
				}'
			);
		}
	}

	/**
	 * Make it noon on a midweek meeting day on which p-midweek has a platform duty and p-weekend has none.
	 *
	 * @return string Today's date in the site's time zone.
	 */
	/**
	 * An administrator device as pairing stores it: the account, and its linked publisher or none.
	 */
	private static function seedAdministrator( WebPushFakeWpdb $db, string $deviceId, int $userId, ?string $participantId ): void {
		self::seed( $db, $deviceId, (string) $participantId );
		$db->devices[ $deviceId ] = array(
			'mode'           => 'admin',
			'wp_user_id'     => $userId,
			'participant_id' => $participantId,
			'scopes'         => null === $participantId ? 'schedule:read' : 'schedule:read assignments:self',
		) + $db->devices[ $deviceId ];
	}

	/**
	 * No delivery query may narrow the devices by their kind, account or permissions. Only
	 * marking a new message leaves out the administrator devices of the account that sent it.
	 * Which app a device has is read with its row, because only the web app gets words.
	 */
	private static function assertDevicesAreNotChosenByKind( WebPushFakeWpdb $db ): void {
		self::assertNotSame( array(), $db->queries );
		foreach ( $db->queries as $query ) {
			$query = str_replace( array( "AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> 0 )", 'SELECT s.*, d.participant_id, d.platform FROM' ), '', $query );
			self::assertDoesNotMatchRegularExpression( '/\bd\.(mode|scopes|wp_user_id|platform)\b/', $query );
		}
	}

	public function test_an_administrator_device_gets_messages_inbox_updates_and_assignment_reminders_as_a_publisher_device_does(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$today           = self::seedMidweekDutyToday( $db );
		// The same brother on his publisher device and on his administrator device, an
		// administrator whose account has no linked publisher, and somebody with nothing on.
		self::seed( $db, 'dev-publisher', 'p-midweek' );
		self::seedAdministrator( $db, 'dev-admin-linked', 7, 'p-midweek' );
		self::seedAdministrator( $db, 'dev-admin-unlinked', 8, null );
		self::seed( $db, 'dev-other', 'p-other' );
		$waiting = static fn( string $column ): array => array_keys( array_filter( $db->subscriptions, static fn( array $row ): bool => 1 === (int) $row[ $column ] ) );

		// A congregation message: every device that wants them, linked to a publisher or not.
		Web_Push::queue_new_message();
		self::assertSame( array( 'dev-publisher', 'dev-admin-linked', 'dev-admin-unlinked', 'dev-other' ), $waiting( 'message_pending' ) );
		self::assertSame( 4, Web_Push::deliver_pending_messages() );

		// A notice in his Inbox (his own, or one sent to him for a responsibility): both of his devices.
		Web_Push::queue_inbox_updates( array( 'p-midweek' ) );
		self::assertSame( array( 'dev-publisher', 'dev-admin-linked' ), $waiting( 'inbox_pending' ) );
		$GLOBALS['clm_test_http']['calls'] = array();
		self::assertSame( 2, Web_Push::deliver_pending_inbox() );
		self::assertSame(
			array( 'https://web.push.apple.com/dev-admin-linked', 'https://web.push.apple.com/dev-publisher' ),
			array_column( $GLOBALS['clm_test_http']['calls'], 'url' )
		);

		// His part at today's meeting: both of his devices, once.
		$GLOBALS['clm_test_http']['calls'] = array();
		self::assertSame( 2, Web_Push::send_due_assignment_reminders() );
		self::assertSame( $today, $db->subscriptions['dev-admin-linked']['last_assignment_reminder_date'] );
		self::assertSame( $today, $db->subscriptions['dev-publisher']['last_assignment_reminder_date'] );
		self::assertNull( $db->subscriptions['dev-admin-unlinked']['last_assignment_reminder_date'], 'No publisher, so no parts of his own to be reminded of.' );
		self::assertNull( $db->subscriptions['dev-other']['last_assignment_reminder_date'] );
		self::assertSame( 0, Web_Push::send_due_assignment_reminders() );

		// The administrator device turns its own choices off, as a publisher device does.
		$db->subscriptions['dev-admin-linked']['notify_inbox'] = 0;
		Web_Push::queue_inbox_updates( array( 'p-midweek' ) );
		self::assertSame( array( 'dev-publisher' ), $waiting( 'inbox_pending' ) );

		// Disconnected or revoked: nothing more is sent to it.
		$db->subscriptions['dev-admin-unlinked']['message_pending'] = 0;
		$db->devices['dev-admin-unlinked']['revoked_at']             = '2026-01-01 00:00:00';
		Web_Push::queue_new_message();
		$GLOBALS['clm_test_http']['calls'] = array();
		Web_Push::deliver_pending_messages();
		self::assertNotContains( 'https://web.push.apple.com/dev-admin-unlinked', array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );

		self::assertDevicesAreNotChosenByKind( $db );
	}

	public function test_an_administrator_device_gets_the_report_reminder_for_its_linked_publisher_only(): void {
		$db                           = new WebPushFakeWpdb();
		$GLOBALS['wpdb']              = $db;
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2026-04-01 19:00:00';
		$db->settingsRows             = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderDays',
				'setting_value' => '[1]',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderHour',
				'setting_value' => '19',
				'is_encrypted'  => 0,
			),
		);
		$publisher                    = static fn( string $id ): array => array(
			'id'         => $id,
			'active'     => 1,
			'join_date'  => '2025-01-01',
			'leave_date' => null,
		);
		$db->participants             = array( $publisher( 'p-owes' ), $publisher( 'p-sent' ) );
		$db->fieldServiceReports      = array(
			array(
				'participant_id' => 'p-sent',
				'month'          => 3,
				'year'           => 2026,
			),
		);
		self::seedAdministrator( $db, 'dev-admin-owes', 7, 'p-owes' );
		self::seedAdministrator( $db, 'dev-admin-sent', 8, 'p-sent' );
		self::seedAdministrator( $db, 'dev-admin-unlinked', 9, null );

		self::assertSame( 1, Web_Push::send_due_report_reminders() );
		self::assertSame( array( 'https://web.push.apple.com/dev-admin-owes' ), array_column( $GLOBALS['clm_test_http']['calls'], 'url' ) );
		self::assertSame( '2026-03:01', $db->subscriptions['dev-admin-owes']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-admin-sent']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-admin-unlinked']['last_report_reminder_key'], 'No publisher, so no report of his own.' );
		// The lock screen says nothing about whose report or what is in it.
		self::assertSame(
			array( 'type', 'tag', 'url' ),
			array_keys( (array) json_decode( Web_Push::generic_payload_json( 'report_reminder' ), true ) )
		);
		self::assertSame( 0, Web_Push::send_due_report_reminders() );
		self::assertDevicesAreNotChosenByKind( $db );
	}

	private static function seedMidweekDutyToday( WebPushFakeWpdb $db ): string {
		// Noon in the site's time zone, whatever the time is where the tests run.
		$offset                       = 12 - (int) gmdate( 'G' );
		$zone                         = sprintf( '%s%02d:00', $offset < 0 ? '-' : '+', abs( $offset ) );
		$GLOBALS['clm_test_timezone'] = $zone;
		$now                          = new DateTimeImmutable( 'now', new DateTimeZone( $zone ) );
		$today                        = $now->format( 'Y-m-d' );
		$monday                       = $now->modify( '-' . ( (int) $now->format( 'N' ) - 1 ) . ' days' );
		$sunday                       = $monday->modify( '+6 days' );

		// Today is the midweek meeting; this week's weekend meeting is neither today nor tomorrow.
		$supportRoles                                  = Congregation_Profile::defaults()['supportRoles'];
		$supportRoles['platform']['meetingScope']      = 'midweek';
		$supportRoles['hallAttendant']['meetingScope'] = 'weekend';
		$GLOBALS['clm_test_congregation_profile']      = array(
			'midweekMeetingDay' => strtolower( $now->format( 'l' ) ),
			'weekendMeetingDay' => strtolower( $now->modify( '+3 days' )->format( 'l' ) ),
			'supportRoles'      => $supportRoles,
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$db->weeks              = array(
			array(
				'id'        => 'week-1',
				'year'      => (int) $monday->format( 'Y' ),
				'month'     => (int) $monday->format( 'n' ),
				'week_date' => strtoupper( $monday->format( 'F' ) ) . ' ' . $monday->format( 'j' ) . '-'
					. ( $sunday->format( 'n' ) === $monday->format( 'n' ) ? '' : strtoupper( $sunday->format( 'F' ) ) . ' ' )
					. $sunday->format( 'j' ),
			),
		);
		$db->supportAssignments = array(
			array(
				'meeting_week_id' => 'week-1',
				'role'            => 'platform',
				'participant_id'  => 'p-midweek',
			),
			array(
				'meeting_week_id' => 'week-1',
				'role'            => 'hallAttendant',
				'participant_id'  => 'p-weekend',
			),
		);
		return $today;
	}

	private static function assertVapidUnavailable(): void {
		try {
			Web_Push::vapid_public_key();
			self::fail( 'The VAPID key should be unavailable.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 503, $error->status() );
			self::assertSame( 'web_push_unavailable', $error->error_code() );
		}
	}

	/** A real P-256 public key, as a browser's subscription carries it (65 bytes). */
	private static function subscriberPublicKey(): string {
		$key = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		self::assertNotFalse( $key );
		$details = openssl_pkey_get_details( $key );
		self::assertIsArray( $details );
		return "\x04"
			. str_pad( (string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT )
			. str_pad( (string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT );
	}

	/**
	 * A stored subscription row for one device.
	 *
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	private static function subscriptionRow( string $deviceId, string $endpoint, array $overrides = array() ): array {
		static $publicKey = null;
		$publicKey      ??= Web_Push::base64url_encode( self::subscriberPublicKey() );
		return $overrides + array(
			'device_id'                     => $deviceId,
			'endpoint_hash'                 => hash( 'sha256', $endpoint ),
			'subscription_ciphertext'       => Crypto::encrypt(
				(string) wp_json_encode(
					array(
						'endpoint' => $endpoint,
						'p256dh'   => $publicKey,
						'auth'     => Web_Push::base64url_encode( str_repeat( "\x44", 16 ) ),
					)
				),
				'web_push_subscription',
				$deviceId
			),
			'notify_messages'               => 1,
			'notify_assignments'            => 1,
			'notify_inbox'                  => 1,
			'notify_reports'                => 1,
			'last_assignment_reminder_date' => null,
			'last_report_reminder_key'      => null,
			'message_pending'               => 0,
			'inbox_pending'                 => 0,
			'failed_attempts'               => 0,
			'created_at'                    => '2026-01-01 10:00:00',
			'updated_at'                    => '2026-01-01 10:00:00',
		);
	}

	/**
	 * Add a connected device with notifications on.
	 *
	 * @param array<string,mixed> $overrides Subscription columns to change.
	 */
	private static function seed( WebPushFakeWpdb $db, string $deviceId, string $participantId, array $overrides = array(), ?string $endpoint = null ): void {
		$db->devices[ $deviceId ]       = array(
			'participant_id'     => $participantId,
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		$db->subscriptions[ $deviceId ] = self::subscriptionRow( $deviceId, $endpoint ?? 'https://web.push.apple.com/' . $deviceId, $overrides );
	}

	/** @return array<string,mixed> */
	private static function httpAnswer( int $code ): array {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => array(),
			'body'     => '',
		);
	}

	private static function rawEcdsaP256ToDer( string $raw ): string {
		$r = ltrim( substr( $raw, 0, 32 ), "\x00" );
		$s = ltrim( substr( $raw, 32, 32 ), "\x00" );
		if ( '' === $r ) {
			$r = "\x00";
		} elseif ( ord( $r[0] ) >= 0x80 ) {
			$r = "\x00" . $r;
		}
		if ( '' === $s ) {
			$s = "\x00";
		} elseif ( ord( $s[0] ) >= 0x80 ) {
			$s = "\x00" . $s;
		}
		$seq = "\x02" . chr( strlen( $r ) ) . $r . "\x02" . chr( strlen( $s ) ) . $s;
		return "\x30" . chr( strlen( $seq ) ) . $seq;
	}

	public function test_report_reminder_generic_payload_is_strictly_privacy_minimized(): void {
		$json = Web_Push::generic_payload_json( 'report_reminder' );
		$data = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
		self::assertSame(
			array(
				'type' => 'report_reminder',
				'tag'  => 'clm-report_reminder',
				'url'  => '/clm/app/',
			),
			$data
		);
	}

	public function test_validate_subscription_input_handles_notify_reports_and_defaults_to_assignments(): void {
		$publicKey = Web_Push::base64url_encode( self::subscriberPublicKey() );
		$auth      = Web_Push::base64url_encode( str_repeat( "\x44", 16 ) );
		$base      = array(
			'endpoint' => 'https://web.push.apple.com/sub-1',
			'keys'     => array(
				'p256dh' => $publicKey,
				'auth'   => $auth,
			),
		);

		// Not sent: left for save_subscription() to decide.
		$absent = Web_Push::validate_subscription_input( $base + array( 'notifyAssignments' => false ) );
		self::assertNull( $absent['notifyReports'] );

		$explicitOn = Web_Push::validate_subscription_input(
			$base + array(
				'notifyAssignments' => false,
				'notifyReports'     => true,
			)
		);
		self::assertTrue( $explicitOn['notifyReports'] );
	}

	public function test_saving_without_the_report_choice_keeps_the_stored_one(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$input           = array(
			'endpoint'          => 'https://web.push.apple.com/dev-1',
			'keys'              => array(
				'p256dh' => Web_Push::base64url_encode( self::subscriberPublicKey() ),
				'auth'   => Web_Push::base64url_encode( str_repeat( "\x44", 16 ) ),
			),
			'notifyAssignments' => true,
		);
		self::seed( $db, 'dev-1', 'p-1', array( 'notify_reports' => 0 ) );

		// A page cached from before report reminders must not turn them back on.
		self::assertFalse( Web_Push::save_subscription( 'dev-1', $input )['notifyReports'] );
		self::assertSame( 0, $db->subscriptions['dev-1']['notify_reports'] );

		self::assertTrue( Web_Push::save_subscription( 'dev-1', $input + array( 'notifyReports' => true ) )['notifyReports'] );
		self::assertSame( 1, $db->subscriptions['dev-1']['notify_reports'] );
	}

	public function test_the_subscription_answers_say_whether_the_congregation_sends_report_reminders(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$input           = array(
			'endpoint' => 'https://web.push.apple.com/dev-1',
			'keys'     => array(
				'p256dh' => Web_Push::base64url_encode( self::subscriberPublicKey() ),
				'auth'   => Web_Push::base64url_encode( str_repeat( "\x44", 16 ) ),
			),
		);

		// The congregation switch is off until someone turns it on: the device's own choice is
		// still on, and the page is told that nothing is sent.
		$unsubscribed = Web_Push::status_for_device( 'dev-1' );
		self::assertFalse( $unsubscribed['subscribed'] );
		self::assertFalse( $unsubscribed['reportRemindersAvailable'] );
		self::seed( $db, 'dev-1', 'p-1' );
		$saved = Web_Push::save_subscription( 'dev-1', $input );
		self::assertTrue( $saved['notifyReports'] );
		self::assertFalse( $saved['reportRemindersAvailable'] );
		$status = Web_Push::status_for_device( 'dev-1' );
		self::assertTrue( $status['subscribed'] );
		self::assertTrue( $status['notifyReports'] );
		self::assertFalse( $status['reportRemindersAvailable'] );

		$db->settingsRows = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
		);
		self::assertTrue( Web_Push::status_for_device( 'dev-1' )['reportRemindersAvailable'] );
		self::assertTrue( Web_Push::save_subscription( 'dev-1', $input )['reportRemindersAvailable'] );
	}

	public function test_report_reminders_respect_enabled_flag_milestone_days_and_delivery_hour(): void {
		$db                           = new WebPushFakeWpdb();
		$GLOBALS['wpdb']              = $db;
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2026-04-08 19:00:00';
		$db->participants             = array(
			array(
				'id'         => 'p-unsubmitted',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
		);
		self::seed( $db, 'dev-1', 'p-unsubmitted' );

		// Disabled by default: nothing sent.
		self::assertSame( 0, Web_Push::send_due_report_reminders() );

		// Enable with default days [1, 8, 15] and hour 19.
		$db->settingsRows = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderDays',
				'setting_value' => '[1,8,15]',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderHour',
				'setting_value' => '19',
				'is_encrypted'  => 0,
			),
		);

		// Before delivery hour (18:00 < 19): skipped.
		$GLOBALS['clm_test_now'] = '2026-04-08 18:00:00';
		self::assertSame( 0, Web_Push::send_due_report_reminders() );

		// After daytime window (21:00 > 20): skipped.
		$GLOBALS['clm_test_now'] = '2026-04-08 21:00:00';
		self::assertSame( 0, Web_Push::send_due_report_reminders() );

		// Non-milestone day (9th): skipped.
		$GLOBALS['clm_test_now'] = '2026-04-09 19:00:00';
		self::assertSame( 0, Web_Push::send_due_report_reminders() );

		// Milestone day at configured hour (8th at 19:00): sends once and stamps 2026-03:08.
		$GLOBALS['clm_test_now'] = '2026-04-08 19:00:00';
		self::assertSame( 1, Web_Push::send_due_report_reminders() );
		self::assertSame( '2026-03:08', $db->subscriptions['dev-1']['last_report_reminder_key'] );

		// Second run on the same milestone day is deduplicated.
		self::assertSame( 0, Web_Push::send_due_report_reminders() );

		// Next milestone day (15th at 19:00): sends again and updates stamp to 2026-03:15.
		$GLOBALS['clm_test_now'] = '2026-04-15 19:00:00';
		self::assertSame( 1, Web_Push::send_due_report_reminders() );
		self::assertSame( '2026-03:15', $db->subscriptions['dev-1']['last_report_reminder_key'] );
	}

	public function test_report_reminders_target_unsubmitted_publishers_and_authorized_delegates_only(): void {
		$db                           = new WebPushFakeWpdb();
		$GLOBALS['wpdb']              = $db;
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2026-04-01 19:00:00';
		$db->settingsRows             = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderDays',
				'setting_value' => '[1,8,15]',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderHour',
				'setting_value' => '19',
				'is_encrypted'  => 0,
			),
		);
		$db->participants             = array(
			array(
				'id'         => 'p-unsubmitted',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-submitted',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-inactive',
				'active'     => 0,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-former',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => '2026-03-20',
			),
			array(
				'id'         => 'p-new',
				'active'     => 1,
				'join_date'  => '2026-04-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-direct-del',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-family-del',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
			array(
				'id'         => 'p-opted-out',
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			),
		);
		// Due period on 2026-04-01 is March 2026 (month=3, year=2026).
		$db->fieldServiceReports = array(
			array(
				'participant_id' => 'p-submitted',
				'month'          => 3,
				'year'           => 2026,
			),
			array(
				'participant_id' => 'p-direct-del',
				'month'          => 3,
				'year'           => 2026,
			),
			array(
				'participant_id' => 'p-family-del',
				'month'          => 3,
				'year'           => 2026,
			),
		);
		$db->reportDelegates     = array(
			array(
				'subject_participant_id'  => 'p-unsubmitted',
				'delegate_participant_id' => 'p-direct-del',
				'revoked_at'              => null,
			),
		);
		$db->familyMembers       = array(
			array(
				'family_id'             => 'fam-1',
				'participant_id'        => 'p-unsubmitted',
				'can_report_for_family' => 0,
			),
			array(
				'family_id'             => 'fam-1',
				'participant_id'        => 'p-family-del',
				'can_report_for_family' => 1,
			),
		);

		self::seed( $db, 'dev-unsubmitted', 'p-unsubmitted' );
		self::seed( $db, 'dev-submitted', 'p-submitted' );
		self::seed( $db, 'dev-inactive', 'p-inactive' );
		self::seed( $db, 'dev-former', 'p-former' );
		self::seed( $db, 'dev-new', 'p-new' );
		self::seed( $db, 'dev-direct-del', 'p-direct-del' );
		self::seed( $db, 'dev-family-del', 'p-family-del' );
		self::seed( $db, 'dev-opted-out', 'p-opted-out', array( 'notify_reports' => 0 ) );

		$sent = Web_Push::send_due_report_reminders();
		self::assertSame( 3, $sent );
		self::assertSame( '2026-03:01', $db->subscriptions['dev-unsubmitted']['last_report_reminder_key'] );
		self::assertSame( '2026-03:01', $db->subscriptions['dev-direct-del']['last_report_reminder_key'] );
		self::assertSame( '2026-03:01', $db->subscriptions['dev-family-del']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-submitted']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-inactive']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-former']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-new']['last_report_reminder_key'] );
		self::assertNull( $db->subscriptions['dev-opted-out']['last_report_reminder_key'] );
	}

	public function test_settings_report_reminder_config_defaults_and_validation(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::assertSame(
			array(
				'enabled' => false,
				'days'    => array( 1, 8, 15 ),
				'hour'    => 19,
			),
			Settings::report_reminder_config()
		);

		$db->settingsRows = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderDays',
				'setting_value' => '[15,1,8,1]',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderHour',
				'setting_value' => '18',
				'is_encrypted'  => 0,
			),
		);
		self::assertSame(
			array(
				'enabled' => true,
				'days'    => array( 1, 8, 15 ),
				'hour'    => 18,
			),
			Settings::report_reminder_config()
		);
	}

	public function test_maybe_spawn_cron_deduplicates_within_request_and_table_exists_caches_positive_lookups(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-1', 'p-1' );
		self::seed( $db, 'dev-2', 'p-2' );

		$GLOBALS['clm_test_cron_spawns'] = 0;
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		Web_Push::queue_inbox_updates( array( 'p-2' ) );
		Web_Push::queue_new_message();

		self::assertSame( 1, $GLOBALS['clm_test_cron_spawns'] );
		$show_tables = array_values(
			array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'SHOW TABLES LIKE' ) )
		);
		self::assertCount( 1, $show_tables, 'table_exists() should cache positive lookups for the request.' );

		// Resetting runtime caches allows fresh schema lookup and cron spawn in tests.
		Web_Push::reset_runtime_caches_for_tests();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( 2, $GLOBALS['clm_test_cron_spawns'] );
		$show_tables_after = array_values(
			array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'SHOW TABLES LIKE' ) )
		);
		self::assertCount( 2, $show_tables_after );
	}

	#[RunInSeparateProcess]
	public function test_maybe_spawn_cron_skips_spawn_cron_when_doing_cron(): void {
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-1', 'p-1' );
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_cron_spawns'] = 0;

		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		Web_Push::queue_new_message();

		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-1']['inbox_pending'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-1']['message_pending'] );
	}

	#[RunInSeparateProcess]
	public function test_php_fpm_single_dispatcher_handoff_and_conditional_cron_fallback(): void {
		eval( 'function fastcgi_finish_request(): bool { ++$GLOBALS["clm_test_finished"]; return $GLOBALS["clm_test_can_finish"]; }' );
		$GLOBALS['clm_test_finished']            = 0;
		$GLOBALS['clm_test_can_finish']          = true;
		$GLOBALS['clm_test_actions']['shutdown'] = array();
		$GLOBALS['clm_test_cron_spawns']         = 0;

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );

		// 1. Immediate dispatch on PHP-FPM uses post-response worker, schedules deferred fallback, and never spawns cron.
		$before = time();
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'], 'PHP-FPM request must not spawn loopback WP-Cron during the request.' );
		self::assertGreaterThanOrEqual( $before + 15, (int) $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ] );
		self::assertGreaterThanOrEqual( $before + 15, (int) $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		self::assertCount( 1, $GLOBALS['clm_test_actions']['shutdown'][ PHP_INT_MAX ] ?? array() );

		// Draining all pending rows within AFTER_RESPONSE_BUDGET leaves spawn_cron() at 0.
		Web_Push::run_after_response();
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'], 'Clean post-response drain must not spawn WP-Cron.' );

		// 2. fastcgi_finish_request() returns false when another plugin has handed the answer over already: the notices go all the same.
		Web_Push::reset_runtime_caches_for_tests();
		unset( $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ], $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		$GLOBALS['clm_test_can_finish']  = false;
		$GLOBALS['clm_test_http']['calls'] = array();
		$before                          = time();
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'] );
		self::assertGreaterThanOrEqual( $before + 15, (int) $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ] );
		self::assertGreaterThanOrEqual( $before + 15, (int) $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );

		Web_Push::run_after_response();
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( array( 0, 0 ), array( (int) $db->subscriptions['dev-a']['message_pending'], (int) $db->subscriptions['dev-a']['inbox_pending'] ) );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'], 'Nothing is left for WP-Cron.' );

		// 3. When pending rows remain after AFTER_RESPONSE_BUDGET expires, run_after_response() reschedules at 0 and spawns cron once.
		Web_Push::reset_runtime_caches_for_tests();
		unset( $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ], $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		$db                              = new WebPushFakeWpdb();
		$GLOBALS['wpdb']                 = $db;
		$GLOBALS['clm_test_can_finish']  = true;
		$GLOBALS['clm_test_cron_spawns'] = 0;
		$GLOBALS['clm_test_http']['calls'] = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			self::seed( $db, sprintf( 'dev-%02d', $i ), sprintf( 'p-%02d', $i ) );
		}
		$now = 1700000000.0;
		Web_Push::set_clock_for_tests( static function () use ( &$now ): float {
			return $now;
		} );
		$GLOBALS['clm_test_http']['response'] = static function () use ( &$now ): array {
			if ( count( $GLOBALS['clm_test_http']['calls'] ) >= 10 ) {
				$now += 15.0;
			}
			return self::httpAnswer( 201 );
		};

		$before = time();
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-without-a-device' ) );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'] );
		self::assertGreaterThanOrEqual( $before + 15, (int) $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ] );

		Web_Push::run_after_response();
		self::assertCount( 10, $GLOBALS['clm_test_http']['calls'] );
		self::assertLessThanOrEqual( time(), (int) $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ] );
		self::assertSame( 1, $GLOBALS['clm_test_cron_spawns'], 'Budget exhaustion with remaining rows must hand off to WP-Cron once.' );
		self::assertArrayNotHasKey( Web_Push::INBOX_HOOK, $GLOBALS['clm_test_scheduled'], 'The other kind has nothing left to send.' );
	}

	#[RunInSeparateProcess]
	#[DataProvider( 'objectCaches' )]
	public function test_a_request_alert_keeps_its_two_minutes_after_an_ordinary_alert_was_sent( bool $external ): void {
		eval( 'function fastcgi_finish_request(): bool { return true; }' );
		wp_using_ext_object_cache( $external );
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		$GLOBALS['clm_test_scheduled']   = array( 'other_plugin_done' => time() );
		$GLOBALS['clm_test_site_events'] = $GLOBALS['clm_test_scheduled'];

		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		$read_before = $GLOBALS['clm_test_site_events'];
		self::assertGreaterThan( time(), $read_before[ Web_Push::INBOX_HOOK ] );
		// While it sends, another plugin queues a job and WP-Cron runs one.
		$GLOBALS['clm_test_http']['response'] = static function (): array {
			$GLOBALS['clm_test_site_events']['other_plugin_job'] = 1700000000;
			unset( $GLOBALS['clm_test_site_events']['other_plugin_done'] );
			return self::httpAnswer( 201 );
		};
		Web_Push::run_after_response();
		self::assertCount( 2, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( array( 'other_plugin_job' => 1700000000 ), $GLOBALS['clm_test_site_events'], 'Everything is sent, so nothing of it stays queued.' );

		// The next request read the list while the event was still there. Its alert gets an event of its own.
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_scheduled'] = $read_before;
		$before                        = time();
		Web_Push::queue_inbox_updates( array( 'p-1' ), 120 );
		self::assertGreaterThanOrEqual( $before + 120, $GLOBALS['clm_test_site_events'][ Web_Push::INBOX_HOOK ] ?? 0 );
		self::assertSame( 1700000000, $GLOBALS['clm_test_site_events']['other_plugin_job'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-a']['inbox_pending'] );
	}

	/** @return array<string, array{0: bool, 1: string}> */
	public static function lateAlerts(): array {
		$cases = array();
		foreach ( self::objectCaches() as $cache => $external ) {
			foreach ( array( 'while the worker sends', 'just before the event goes' ) as $moment ) {
				$cases[ "$moment, $cache" ] = array( $external[0], $moment );
			}
		}
		return $cases;
	}

	#[RunInSeparateProcess]
	#[DataProvider( 'lateAlerts' )]
	public function test_an_alert_another_request_queues_meanwhile_keeps_an_event( bool $external, string $moment ): void {
		eval( 'function fastcgi_finish_request(): bool { return true; }' );
		wp_using_ext_object_cache( $external );
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		self::seed( $db, 'dev-a', 'p-1' );
		self::seed( $db, 'dev-b', 'p-2' );
		$GLOBALS['clm_test_site_events'] = array();
		// The other request marks its device, finds the event that is queued already, and relies on it.
		$other = static function () use ( $db ): void {
			$db->subscriptions['dev-b']['inbox_pending'] = 1;
			self::assertArrayHasKey( Web_Push::INBOX_HOOK, $GLOBALS['clm_test_site_events'] );
		};
		if ( 'while the worker sends' === $moment ) {
			$GLOBALS['clm_test_http']['response'] = static function () use ( $other ): array {
				$other();
				return self::httpAnswer( 201 );
			};
		} else {
			$db->afterLook = $other;
		}

		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		$due = $GLOBALS['clm_test_site_events'][ Web_Push::INBOX_HOOK ];
		Web_Push::run_after_response();
		self::assertCount( 1, $GLOBALS['clm_test_http']['calls'] );
		self::assertSame( 1, (int) $db->subscriptions['dev-b']['inbox_pending'], 'The other request really came in between.' );
		self::assertSame( $due, $GLOBALS['clm_test_site_events'][ Web_Push::INBOX_HOOK ] ?? null );
	}

	#[RunInSeparateProcess]
	public function test_wp_cli_keeps_immediate_cron_dispatch_even_when_fastcgi_finish_request_exists(): void {
		eval( 'function fastcgi_finish_request(): bool { return true; }' );
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		$GLOBALS['clm_test_actions']['shutdown'] = array();
		$GLOBALS['clm_test_cron_spawns']         = 0;
		$db                                      = new WebPushFakeWpdb();
		$GLOBALS['wpdb']                         = $db;
		self::seed( $db, 'dev-1', 'p-1' );

		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );

		self::assertSame( array(), $GLOBALS['clm_test_actions']['shutdown'] );
		self::assertLessThanOrEqual( time(), (int) $GLOBALS['clm_test_scheduled'][ Web_Push::MESSAGE_HOOK ] );
		self::assertLessThanOrEqual( time(), (int) $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		self::assertSame( 1, $GLOBALS['clm_test_cron_spawns'] );
	}

	public function test_reread_scheduled_events_reads_alloptions_again_without_evicting_it_when_ext_object_cache_is_active(): void {
		wp_using_ext_object_cache( true );
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;

		// 1. deliver_pending_kind() rescheduling path.
		self::seed( $db, 'dev-a', 'p-1', array( 'message_pending' => 1 ) );
		$GLOBALS['clm_test_cache_deletes']    = array();
		$GLOBALS['clm_test_alloptions_loads'] = array();
		Web_Push::deliver_pending_messages( microtime( true ) - 1.0 );
		self::assertContains( 'options:cron', $GLOBALS['clm_test_cache_deletes'] );
		self::assertNotContains( 'options:alloptions', $GLOBALS['clm_test_cache_deletes'] );
		self::assertSame( array( true ), $GLOBALS['clm_test_alloptions_loads'] );

		// 2. schedule_retry() path.
		$GLOBALS['clm_test_http']['response'] = static function (): array {
			$GLOBALS['clm_test_cache_deletes']    = array();
			$GLOBALS['clm_test_alloptions_loads'] = array();
			return self::httpAnswer( 503 );
		};
		Web_Push::deliver_pending_messages();
		self::assertContains( 'options:cron', $GLOBALS['clm_test_cache_deletes'] );
		self::assertNotContains( 'options:alloptions', $GLOBALS['clm_test_cache_deletes'] );
		self::assertSame( array( true ), $GLOBALS['clm_test_alloptions_loads'] );

		// 3. run_hourly_job() and send_forgotten_retries() paths.
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		$GLOBALS['clm_test_cache_deletes']    = array();
		$GLOBALS['clm_test_alloptions_loads'] = array();
		Web_Push::run_hourly_job();
		self::assertGreaterThanOrEqual(
			2,
			count( array_filter( $GLOBALS['clm_test_cache_deletes'], static fn( string $key ): bool => 'options:cron' === $key ) ),
			'run_hourly_job() and send_forgotten_retries() must both invalidate options:cron.'
		);
		self::assertNotContains( 'options:alloptions', $GLOBALS['clm_test_cache_deletes'] );
		self::assertGreaterThanOrEqual(
			2,
			count( array_filter( $GLOBALS['clm_test_alloptions_loads'] ) ),
			'run_hourly_job() and send_forgotten_retries() must both read alloptions past the copy of this request.'
		);
	}

	public function test_delivery_stats_write_once_per_pass_for_fifty_devices_across_all_batch_loops(): void {
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;

		// Configure 50 devices (5 chunks of 10): 35 accepted, 10 transient 503, 5 Apple 410 (removed).
		$endpoints = array();
		for ( $i = 1; $i <= 50; $i++ ) {
			$device_id      = sprintf( 'dev-%02d', $i );
			$participant_id = sprintf( 'p-%02d', $i );
			$endpoint       = $i <= 45
				? sprintf( 'https://fcm.googleapis.com/fcm/send/dev-%02d', $i )
				: sprintf( 'https://web.push.apple.com/dev-%02d', $i );
			$endpoints[ $endpoint ] = $i;
			self::seed(
				$db,
				$device_id,
				$participant_id,
				array( 'message_pending' => 1 ),
				$endpoint
			);
		}
		$GLOBALS['clm_test_http']['response'] = static function ( string $url ) use ( $endpoints ): array {
			$index = $endpoints[ $url ] ?? 1;
			if ( $index <= 35 ) {
				return self::httpAnswer( 201 );
			}
			if ( $index <= 45 ) {
				return self::httpAnswer( 503 );
			}
			return self::httpAnswer( 410 );
		};

		// 1. deliver_pending_messages() (5 chunks -> 1 update_option write).
		$GLOBALS['clm_test_option_updates'] = array();
		$sent                               = Web_Push::deliver_pending_messages();
		self::assertSame( 35, $sent );
		$stats_writes = array_values(
			array_filter( $GLOBALS['clm_test_option_updates'], static fn( array $u ): bool => Web_Push::STATS_OPTION === $u[0] )
		);
		self::assertCount( 1, $stats_writes, 'A 50-device message fanout must write delivery stats once per pass.' );
		self::assertSame(
			array(
				'sent'    => 35,
				'failed'  => 15,
				'removed' => 5,
				'lost'    => 0,
			),
			Web_Push::delivery_stats()
		);

		// 2. send_due_assignment_reminders() (5 chunks -> 1 update_option write).
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		unset( $GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ] );
		$GLOBALS['clm_test_option_updates'] = array();
		self::seedMidweekDutyToday( $db );
		$db->supportAssignments = array();
		for ( $i = 1; $i <= 50; $i++ ) {
			$pid = sprintf( 'p-%02d', $i );
			self::seed( $db, sprintf( 'dev-%02d', $i ), $pid );
			$db->supportAssignments[] = array(
				'meeting_week_id' => 'week-1',
				'role'            => 'platform',
				'participant_id'  => $pid,
			);
		}
		$GLOBALS['clm_test_http']['response'] = self::httpAnswer( 201 );
		$sent_assignments                     = Web_Push::send_due_assignment_reminders();
		self::assertSame( 50, $sent_assignments );
		$assignment_stats_writes = array_values(
			array_filter( $GLOBALS['clm_test_option_updates'], static fn( array $u ): bool => Web_Push::STATS_OPTION === $u[0] )
		);
		self::assertCount( 1, $assignment_stats_writes, 'A 50-device assignment reminder pass must write delivery stats once.' );
		self::assertSame( 50, Web_Push::delivery_stats()['sent'] );

		// 3. send_due_report_reminders() (5 chunks -> 1 update_option write).
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		unset( $GLOBALS['clm_test_options'][ Web_Push::STATS_OPTION ] );
		$GLOBALS['clm_test_option_updates'] = array();
		$GLOBALS['clm_test_timezone']       = 'UTC';
		$GLOBALS['clm_test_now']            = '2026-04-01 19:00:00';
		$db->settingsRows                   = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderDays',
				'setting_value' => '[1,8,15]',
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'reportReminderHour',
				'setting_value' => '19',
				'is_encrypted'  => 0,
			),
		);
		for ( $i = 1; $i <= 50; $i++ ) {
			$pid = sprintf( 'p-%02d', $i );
			$db->participants[] = array(
				'id'         => $pid,
				'active'     => 1,
				'join_date'  => '2025-01-01',
				'leave_date' => null,
			);
			self::seed( $db, sprintf( 'dev-%02d', $i ), $pid );
		}
		$sent_reports = Web_Push::send_due_report_reminders();
		self::assertSame( 50, $sent_reports );
		$report_stats_writes = array_values(
			array_filter( $GLOBALS['clm_test_option_updates'], static fn( array $u ): bool => Web_Push::STATS_OPTION === $u[0] )
		);
		self::assertCount( 1, $report_stats_writes, 'A 50-device report reminder pass must write delivery stats once.' );
		self::assertSame( 50, Web_Push::delivery_stats()['sent'] );
	}

	public function test_assignment_reminders_include_hall_cleaning_and_gardening_on_sunday_and_monday(): void {
		$offset                       = 12 - (int) gmdate( 'G' );
		$zone                         = sprintf( '%s%02d:00', $offset < 0 ? '-' : '+', abs( $offset ) );
		$GLOBALS['clm_test_timezone'] = $zone;
		$now                          = new DateTimeImmutable( 'now', new DateTimeZone( $zone ) );
		$today                        = $now->format( 'Y-m-d' );
		$tomorrow                     = $now->modify( '+1 day' )->format( 'Y-m-d' );
		$yesterday                    = $now->modify( '-1 day' )->format( 'Y-m-d' );
		$nextWeek                     = $now->modify( '+7 days' )->format( 'Y-m-d' );

		$participants = array(
			array(
				'id'         => 'p-clean-active',
				'group_id'   => 1,
				'active'     => 1,
				'leave_date' => null,
			),
			array(
				'id'         => 'p-clean-leaving-today',
				'group_id'   => 1,
				'active'     => 1,
				'leave_date' => $today,
			),
			array(
				'id'         => 'p-clean-inactive',
				'group_id'   => 1,
				'active'     => 0,
				'leave_date' => null,
			),
			array(
				'id'         => 'p-clean-departed',
				'group_id'   => 1,
				'active'     => 1,
				'leave_date' => $yesterday,
			),
			array(
				'id'         => 'p-garden-active',
				'group_id'   => 2,
				'active'     => 1,
				'leave_date' => null,
			),
			array(
				'id'         => 'p-next-week',
				'group_id'   => 3,
				'active'     => 1,
				'leave_date' => null,
			),
			array(
				'id'         => 'p-no-group',
				'group_id'   => null,
				'active'     => 1,
				'leave_date' => null,
			),
		);

		// Sunday case (tomorrow = week_start) and Monday case (today = week_start).
		foreach ( array( $tomorrow, $today ) as $dutyWeekStart ) {
			$db                                = new WebPushFakeWpdb();
			$GLOBALS['wpdb']                   = $db;
			$GLOBALS['clm_test_http']['calls'] = array();
			$db->participants                  = $participants;
			$db->hallDuties                    = array(
				array(
					'week_start'      => $dutyWeekStart,
					'duty'            => 'cleaning',
					'group_id'        => 1,
					'congregation_id' => null,
				),
				array(
					'week_start'      => $dutyWeekStart,
					'duty'            => 'gardening',
					'group_id'        => 2,
					'congregation_id' => null,
				),
				// Shared-hall congregation duty: group_id is null, congregation_id is set.
				array(
					'week_start'      => $dutyWeekStart,
					'duty'            => 'cleaning',
					'group_id'        => null,
					'congregation_id' => 99,
				),
				// Following week: must not trigger today.
				array(
					'week_start'      => $nextWeek,
					'duty'            => 'cleaning',
					'group_id'        => 3,
					'congregation_id' => null,
				),
			);

			self::seed( $db, 'dev-clean-active', 'p-clean-active' );
			self::seed( $db, 'dev-clean-leaving', 'p-clean-leaving-today' );
			self::seed( $db, 'dev-clean-inactive', 'p-clean-inactive' );
			self::seed( $db, 'dev-clean-departed', 'p-clean-departed' );
			self::seed( $db, 'dev-garden-active', 'p-garden-active' );
			self::seed( $db, 'dev-next-week', 'p-next-week' );
			self::seed( $db, 'dev-no-group', 'p-no-group' );

			self::assertSame( 3, Web_Push::send_due_assignment_reminders() );
			self::assertSame(
				array(
					'https://web.push.apple.com/dev-clean-active',
					'https://web.push.apple.com/dev-clean-leaving',
					'https://web.push.apple.com/dev-garden-active',
				),
				array_column( $GLOBALS['clm_test_http']['calls'], 'url' )
			);
			self::assertSame( $today, $db->subscriptions['dev-clean-active']['last_assignment_reminder_date'] );
			self::assertSame( $today, $db->subscriptions['dev-clean-leaving']['last_assignment_reminder_date'] );
			self::assertSame( $today, $db->subscriptions['dev-garden-active']['last_assignment_reminder_date'] );
			self::assertNull( $db->subscriptions['dev-clean-inactive']['last_assignment_reminder_date'] );
			self::assertNull( $db->subscriptions['dev-clean-departed']['last_assignment_reminder_date'] );
			self::assertNull( $db->subscriptions['dev-next-week']['last_assignment_reminder_date'] );
			self::assertNull( $db->subscriptions['dev-no-group']['last_assignment_reminder_date'] );

			// Second hourly run on the same day is deduplicated.
			self::assertSame( 0, Web_Push::send_due_assignment_reminders() );
		}
	}

	public function test_shared_hall_only_duties_send_no_web_push_reminders(): void {
		$offset                       = 12 - (int) gmdate( 'G' );
		$zone                         = sprintf( '%s%02d:00', $offset < 0 ? '-' : '+', abs( $offset ) );
		$GLOBALS['clm_test_timezone'] = $zone;
		$now                          = new DateTimeImmutable( 'now', new DateTimeZone( $zone ) );
		$today                        = $now->format( 'Y-m-d' );
		$tomorrow                     = $now->modify( '+1 day' )->format( 'Y-m-d' );
		$db                           = new WebPushFakeWpdb();
		$GLOBALS['wpdb']              = $db;
		$db->hallDuties               = array(
			array(
				'week_start'      => $today,
				'duty'            => 'cleaning',
				'group_id'        => null,
				'congregation_id' => 42,
			),
			array(
				'week_start'      => $tomorrow,
				'duty'            => 'gardening',
				'group_id'        => null,
				'congregation_id' => 42,
			),
		);
		$db->participants             = array(
			array(
				'id'         => 'p-group-1',
				'group_id'   => 1,
				'active'     => 1,
				'leave_date' => null,
			),
			array(
				'id'         => 'p-no-group',
				'group_id'   => null,
				'active'     => 1,
				'leave_date' => null,
			),
		);
		self::seed( $db, 'dev-group-1', 'p-group-1' );
		self::seed( $db, 'dev-no-group', 'p-no-group' );

		self::assertSame( 0, Web_Push::send_due_assignment_reminders() );
		self::assertSame( array(), $GLOBALS['clm_test_http']['calls'] );
	}

	/**
	 * Assert the reminder meeting_weeks query uses covering projection and three (year, month) pairs,
	 * and that any congregation_events query spans at most 14 days.
	 *
	 * @param WebPushFakeWpdb       $db            Fake database with recorded queries.
	 * @param list<array{int,int}>  $expectedPairs Expected (year, month) pairs.
	 * @param bool                  $expectEvents  Whether a congregation_events query is expected.
	 */
	private static function assertBoundedReminderQueries( WebPushFakeWpdb $db, array $expectedPairs, bool $expectEvents = true ): void {
		$weekQueries  = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'clm_meeting_weeks' ) ) );
		$eventQueries = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'clm_congregation_events' ) ) );

		self::assertCount( 1, $weekQueries, 'Expected exactly one meeting_weeks query.' );
		$wq = $weekQueries[0];
		self::assertStringStartsWith( 'SELECT id, week_date, month, year FROM wp_clm_meeting_weeks', $wq );
		self::assertStringNotContainsString( 'SELECT *', $wq );
		self::assertStringNotContainsString( 'year BETWEEN', $wq );
		self::assertStringContainsString( 'ORDER BY year, month, week_date LIMIT 64', $wq );

		preg_match_all( '/\(year = (\d+) AND month = (\d+)\)/', $wq, $matches, PREG_SET_ORDER );
		$actualPairs = array_map( static fn( array $m ): array => array( (int) $m[1], (int) $m[2] ), $matches );
		self::assertSame( $expectedPairs, $actualPairs );

		if ( ! $expectEvents ) {
			self::assertCount( 0, $eventQueries, 'Expected operational_week_states() to be skipped when no weeks overlap.' );
			return;
		}

		// One for the meeting weeks and, when the talk's weekend is another span, one for the talks.
		self::assertContains( count( $eventQueries ), array( 1, 2 ), 'Expected one or two congregation_events queries.' );
		foreach ( $eventQueries as $eventQuery ) {
			self::assertSame( 1, preg_match( "/end_date >= '([^']+)'/", $eventQuery, $startMatch ) );
			self::assertSame( 1, preg_match( "/start_date <= '([^']+)'/", $eventQuery, $endMatch ) );
			$spanStart = new DateTimeImmutable( $startMatch[1], new DateTimeZone( 'UTC' ) );
			$spanEnd   = new DateTimeImmutable( $endMatch[1], new DateTimeZone( 'UTC' ) );
			$spanDays  = (int) $spanStart->diff( $spanEnd )->days + 1;
			self::assertLessThanOrEqual( 14, $spanDays, 'Congregation events query span must not exceed 14 days.' );
		}
	}

	/**
	 * Build a multi-year list of meeting_weeks rows covering 2025-2028.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function multiYearWeeks(): array {
		$weeks  = array();
		$monday = new DateTimeImmutable( '2025-01-06', new DateTimeZone( 'UTC' ) );
		for ( $i = 0; $i < 208; $i++ ) {
			$sunday  = $monday->modify( '+6 days' );
			$label   = strtoupper( $monday->format( 'F' ) ) . ' ' . $monday->format( 'j' ) . '-'
				. ( $sunday->format( 'n' ) === $monday->format( 'n' ) ? '' : strtoupper( $sunday->format( 'F' ) ) . ' ' )
				. $sunday->format( 'j' );
			$weeks[] = array(
				'id'        => 'wk-' . $monday->format( 'Y-m-d' ),
				'week_date' => $label,
				'month'     => (int) $monday->format( 'n' ),
				'year'      => (int) $monday->format( 'Y' ),
			);
			$monday  = $monday->modify( '+7 days' );
		}
		return $weeks;
	}

	public function test_upcoming_assigned_participants_bounds_queries_for_midweek_and_weekend_reminders(): void {
		$supportRoles                                  = Congregation_Profile::defaults()['supportRoles'];
		$supportRoles['platform']['meetingScope']      = 'midweek';
		$supportRoles['hallAttendant']['meetingScope'] = 'weekend';
		$GLOBALS['clm_test_congregation_profile']      = array(
			'midweekMeetingDay'      => 'wednesday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
			'supportRoles'           => $supportRoles,
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$db                     = new WebPushFakeWpdb();
		$GLOBALS['wpdb']        = $db;
		$db->weeks              = self::multiYearWeeks();
		$db->meetingParts       = array(
			array( 'id' => 'part-due', 'meeting_week_id' => 'wk-2026-06-08' ),
			array( 'id' => 'part-old', 'meeting_week_id' => 'wk-2025-06-09' ),
		);
		$db->assignments        = array(
			array( 'meeting_part_id' => 'part-due', 'participant_id' => 'p-part-due' ),
			array( 'meeting_part_id' => 'part-old', 'participant_id' => 'p-part-old' ),
		);
		$db->supportAssignments = array(
			array( 'meeting_week_id' => 'wk-2026-06-08', 'role' => 'platform', 'participant_id' => 'p-sup-midweek' ),
			array( 'meeting_week_id' => 'wk-2026-06-08', 'role' => 'hallAttendant', 'participant_id' => 'p-sup-weekend' ),
			array( 'meeting_week_id' => 'wk-2025-06-09', 'role' => 'platform', 'participant_id' => 'p-sup-old' ),
		);

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );

		// Midweek Wednesday 2026-06-10 (tomorrow Thursday 2026-06-11).
		/** @var array<string,bool> $midweekResult */
		$midweekResult = $method->invoke( null, '2026-06-10', '2026-06-11' );
		self::assertArrayHasKey( 'p-part-due', $midweekResult );
		self::assertArrayHasKey( 'p-sup-midweek', $midweekResult );
		self::assertArrayNotHasKey( 'p-sup-weekend', $midweekResult );
		self::assertArrayNotHasKey( 'p-part-old', $midweekResult );
		self::assertArrayNotHasKey( 'p-sup-old', $midweekResult );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );

		// Weekend Saturday 2026-06-13 (tomorrow Sunday 2026-06-14).
		$db->queries = array();
		Support_Digests::reset_operational_week_cache();
		/** @var array<string,bool> $weekendResult */
		$weekendResult = $method->invoke( null, '2026-06-13', '2026-06-14' );
		self::assertArrayHasKey( 'p-sup-weekend', $weekendResult );
		self::assertArrayNotHasKey( 'p-part-due', $weekendResult );
		self::assertArrayNotHasKey( 'p-sup-midweek', $weekendResult );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );
	}

	public function test_upcoming_assigned_participants_handles_sunday_to_monday_two_week_overlap(): void {
		$supportRoles                                  = Congregation_Profile::defaults()['supportRoles'];
		$supportRoles['platform']['meetingScope']      = 'midweek';
		$supportRoles['hallAttendant']['meetingScope'] = 'weekend';
		$GLOBALS['clm_test_congregation_profile']      = array(
			'midweekMeetingDay'      => 'monday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
			'supportRoles'           => $supportRoles,
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$db                     = new WebPushFakeWpdb();
		$GLOBALS['wpdb']        = $db;
		$db->weeks              = self::multiYearWeeks();
		$db->meetingParts       = array(
			array( 'id' => 'part-mon', 'meeting_week_id' => 'wk-2026-06-08' ),
		);
		$db->assignments        = array(
			array( 'meeting_part_id' => 'part-mon', 'participant_id' => 'p-next-monday' ),
		);
		$db->supportAssignments = array(
			array( 'meeting_week_id' => 'wk-2026-06-01', 'role' => 'hallAttendant', 'participant_id' => 'p-this-sunday' ),
			array( 'meeting_week_id' => 'wk-2026-06-08', 'role' => 'platform', 'participant_id' => 'p-next-monday-sup' ),
		);

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );
		/** @var array<string,bool> $result */
		$result = $method->invoke( null, '2026-06-07', '2026-06-08' );

		self::assertArrayHasKey( 'p-this-sunday', $result );
		self::assertArrayHasKey( 'p-next-monday', $result );
		self::assertArrayHasKey( 'p-next-monday-sup', $result );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );
	}

	public function test_upcoming_assigned_participants_handles_cross_year_and_month_end_boundaries(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		// 1. Dec 31 -> Jan 1 cross-year week stored under (2026, 12).
		$db               = new WebPushFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->weeks        = self::multiYearWeeks();
		$db->meetingParts = array(
			array( 'id' => 'part-ny', 'meeting_week_id' => 'wk-2026-12-28' ),
		);
		$db->assignments  = array(
			array( 'meeting_part_id' => 'part-ny', 'participant_id' => 'p-new-year' ),
		);

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );
		/** @var array<string,bool> $nyResult */
		$nyResult = $method->invoke( null, '2026-12-31', '2027-01-01' );
		self::assertArrayHasKey( 'p-new-year', $nyResult );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 11 ), array( 2026, 12 ), array( 2027, 1 ) ) );

		// 2. Month-end March 31 must anchor to YYYY-MM-01 so February (2026, 2) is not skipped.
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'wednesday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$db2               = new WebPushFakeWpdb();
		$GLOBALS['wpdb']   = $db2;
		$db2->weeks        = self::multiYearWeeks();
		$db2->meetingParts = array(
			array( 'id' => 'part-mar31', 'meeting_week_id' => 'wk-2026-03-30' ),
		);
		$db2->assignments  = array(
			array( 'meeting_part_id' => 'part-mar31', 'participant_id' => 'p-mar31' ),
		);

		/** @var array<string,bool> $marResult */
		$marResult = $method->invoke( null, '2026-03-31', '2026-04-01' );
		self::assertArrayHasKey( 'p-mar31', $marResult );
		self::assertBoundedReminderQueries( $db2, array( array( 2026, 2 ), array( 2026, 3 ), array( 2026, 4 ) ) );
	}

	/** Nobody is reminded of a talk whose weekend meeting an event cancels, nor its speaker and his host in a circuit visit; a talk on another day goes ahead. */
	public function test_nobody_is_reminded_of_a_talk_on_a_cancelled_weekend(): void {
		$GLOBALS['clm_test_congregation_profile'] = array( 'weekendMeetingDay' => 'sunday' );
		Congregation_Profile::reset();
		$method          = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );
		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$people          = static fn( string $day ): array => array(
			'speaker_participant_id'           => 'speaker-' . $day,
			'chairman_participant_id'          => 'chairman-' . $day,
			'watchtower_reader_participant_id' => 'reader-' . $day,
		);
		$db->talks       = array(
			array( 'id' => 'talk-13', 'date' => '2026-06-13' ) + $people( 'saturday' ),
			array( 'id' => 'talk-14', 'date' => '2026-06-14' ) + $people( 'sunday' ),
		);
		$db->talkHosts   = array(
			array( 'id' => 'talk-13', 'date' => '2026-06-13', 'participant_id' => 'host-saturday' ),
			array( 'id' => 'talk-14', 'date' => '2026-06-14', 'participant_id' => 'host-sunday' ),
		);
		$reminded        = static function ( array $event ) use ( $db, $method ): array {
			$db->events = array(
				$event + array(
					'id'         => 'event-1',
					'label'      => 'Hall floor repairs',
					'start_date' => '2026-06-10',
					'end_date'   => '2026-06-10',
				),
			);
			Support_Digests::reset_operational_week_cache();
			return array_keys( $method->invoke( null, '2026-06-13', '2026-06-14' ) );
		};
		$saturday        = array( 'speaker-saturday', 'chairman-saturday', 'reader-saturday', 'host-saturday' );
		$everyone        = array( 'speaker-saturday', 'chairman-saturday', 'reader-saturday', 'speaker-sunday', 'chairman-sunday', 'reader-sunday', 'host-saturday', 'host-sunday' );

		self::assertSame( $saturday, $reminded( array( 'type' => 'other', 'cancels_midweek' => '0', 'cancels_weekend' => '1' ) ) );
		// An older assembly cancels the whole week without a choice of its own.
		self::assertSame( $saturday, $reminded( array( 'type' => 'assembly' ) ) );
		self::assertSame( $everyone, $reminded( array( 'type' => 'assembly', 'cancels_midweek' => '1', 'cancels_weekend' => '0' ) ) );
		self::assertSame(
			array( 'speaker-saturday', 'chairman-saturday', 'reader-saturday', 'chairman-sunday', 'reader-sunday', 'host-saturday' ),
			$reminded( array( 'type' => 'circuit-visit' ) )
		);
	}

	public function test_upcoming_assigned_participants_respects_cancelled_weeks_and_circuit_visit_rescheduling(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'wednesday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );

		// 1. Cancelled week: participants must not be returned.
		$db               = new WebPushFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->weeks        = self::multiYearWeeks();
		$db->meetingParts = array(
			array( 'id' => 'part-cancel', 'meeting_week_id' => 'wk-2026-06-08' ),
		);
		$db->assignments  = array(
			array( 'meeting_part_id' => 'part-cancel', 'participant_id' => 'p-cancelled' ),
		);
		$db->events       = array(
			array(
				'id'         => 'evt-assembly',
				'type'       => 'assembly',
				'label'      => 'Circuit Assembly',
				'start_date' => '2026-06-13',
				'end_date'   => '2026-06-14',
			),
		);

		/** @var array<string,bool> $cancelledResult */
		$cancelledResult = $method->invoke( null, '2026-06-10', '2026-06-11' );
		self::assertArrayNotHasKey( 'p-cancelled', $cancelledResult );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );

		// The assembly cancels the weekend only: the midweek meeting is held, and its people are reminded.
		$db->events[0] += array(
			'cancels_midweek' => '0',
			'cancels_weekend' => '1',
		);
		Support_Digests::reset_operational_week_cache();
		self::assertArrayHasKey( 'p-cancelled', $method->invoke( null, '2026-06-10', '2026-06-11' ) );
		$db->events[0]['cancels_midweek'] = '1';
		$db->events[0]['cancels_weekend'] = '0';
		Support_Digests::reset_operational_week_cache();
		self::assertArrayNotHasKey( 'p-cancelled', $method->invoke( null, '2026-06-10', '2026-06-11' ) );

		// 2. Circuit-visit rescheduled week: midweek moves from Wednesday 2026-06-10 to Tuesday 2026-06-09.
		Support_Digests::reset_operational_week_cache();
		$db->queries = array();
		$db->events  = array(
			array(
				'id'                    => 'evt-cv',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit Overseer Visit',
				'start_date'            => '2026-06-09',
				'end_date'              => '2026-06-14',
				'circuit_overseer_name' => 'Brother Smith',
				'service_talk_title'    => 'Keep On the Watch',
				'closing_song_number'   => 120,
			),
		);

		// Monday 2026-06-08 (tomorrow is rescheduled Tuesday 2026-06-09) -> included.
		/** @var array<string,bool> $cvMonday */
		$cvMonday = $method->invoke( null, '2026-06-08', '2026-06-09' );
		self::assertArrayHasKey( 'p-cancelled', $cvMonday );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );

		// Wednesday 2026-06-10 (nominal day, after rescheduled Tuesday) -> not included.
		Support_Digests::reset_operational_week_cache();
		$db->queries = array();
		/** @var array<string,bool> $cvWednesday */
		$cvWednesday = $method->invoke( null, '2026-06-10', '2026-06-11' );
		self::assertArrayNotHasKey( 'p-cancelled', $cvWednesday );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ) );
	}

	public function test_upcoming_assigned_participants_skips_operational_week_states_when_no_weeks_overlap(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'wednesday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$db              = new WebPushFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		// Only weeks in the 3-month window that do NOT overlap 2026-06-10..2026-06-11.
		$db->weeks = array(
			array(
				'id'        => 'wk-2026-05-04',
				'week_date' => 'MAY 4-10',
				'month'     => 5,
				'year'      => 2026,
			),
			array(
				'id'        => 'wk-2026-07-06',
				'week_date' => 'JULY 6-12',
				'month'     => 7,
				'year'      => 2026,
			),
		);

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );
		/** @var array<string,bool> $result */
		$result = $method->invoke( null, '2026-06-10', '2026-06-11' );

		self::assertSame( array(), $result );
		self::assertBoundedReminderQueries( $db, array( array( 2026, 5 ), array( 2026, 6 ), array( 2026, 7 ) ), false );
	}
}

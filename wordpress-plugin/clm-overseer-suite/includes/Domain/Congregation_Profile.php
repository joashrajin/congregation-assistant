<?php
/**
 * Non-sensitive, congregation-configurable workflow profile.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central source for workflow assumptions which vary between congregations.
 *
 * Stable internal identifiers remain deliberately separate from operator-owned
 * labels. Existing installations retain the historical behaviour until an
 * overseer changes these settings.
 */
final class Congregation_Profile {
	/**
	 * Supported weekday slugs.
	 *
	 * @var list<string>
	 */
	private const WEEKDAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	/**
	 * Shipped role IDs predate the lowercase custom-ID policy and are permanent
	 * database identifiers. Their exact casing remains reserved for upgrades.
	 *
	 * @var list<string>
	 */
	private const LEGACY_SUPPORT_ROLE_IDS = array(
		'hallAttendant',
		'parkingAttendant1',
		'parkingAttendant2',
		'rovingMicLeft',
		'rovingMicRight',
		'platform',
		'soundControl1',
		'soundControl2',
	);

	/**
	 * Stored profile setting keys.
	 *
	 * @var list<string>
	 */
	private const KEYS = array(
		'congregationName',
		'circuitOverseerName',
		'midweekMeetingDay',
		'circuitVisitMeetingDay',
		'weekendMeetingDay',
		'midweekStartTime',
		'defaultCountry',
		'supportRoles',
		'supportSectionLabels',
		'serviceScheduleKinds',
		'serviceCartDay',
		'talkReminderLeadDays',
		'supportDigestLeadDays',
		'territoryServiceYearStartMonth',
		'cancellingEventTypes',
		'hallCongregations',
		'territoryMapDefaultView',
	);

	/** Other congregations that can share the Kingdom Hall's cleaning rota. */
	public const MAX_HALL_CONGREGATIONS = 4;

	/** Longest name of another congregation at the hall, in characters. */
	public const HALL_CONGREGATION_NAME_MAX_CHARS = 120;

	/** Highest stable ID a congregation at the hall can have. */
	public const MAX_HALL_CONGREGATION_ID = 255;

	/**
	 * Request-local profile cache.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $cache = array();

	/**
	 * Upgrade-safe defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'congregationName'               => '',
			'circuitOverseerName'            => '',
			'midweekMeetingDay'              => 'thursday',
			'circuitVisitMeetingDay'         => 'tuesday',
			'weekendMeetingDay'              => 'sunday',
			'midweekStartTime'               => '19:00',
			'defaultCountry'                 => '',
			'supportRoles'                   => array(
				'hallAttendant'     => self::support_role( 'Hall attendant', 'is_approved_hall_attendant', 'hall', 'security' ),
				'parkingAttendant1' => self::support_role( 'Parking attendant 1', 'is_approved_parking_attendant', 'parking', 'security' ),
				'parkingAttendant2' => self::support_role( 'Parking attendant 2', 'is_approved_parking_attendant', 'parking', 'security' ),
				'rovingMicLeft'     => self::support_role( 'Roving microphone — left', 'is_approved_roving_mic', 'roving', 'sound' ),
				'rovingMicRight'    => self::support_role( 'Roving microphone — right', 'is_approved_roving_mic', 'roving', 'sound' ),
				'platform'          => self::support_role( 'Platform', 'is_approved_platform', 'platform', 'sound' ),
				'soundControl1'     => self::support_role( 'Sound operator 1', 'is_approved_sound_control', 'sound', 'sound' ),
				'soundControl2'     => self::support_role( 'Sound operator 2', 'is_approved_sound_control', 'sound', 'sound' ),
			),
			'supportSectionLabels'           => array(
				'security' => 'Security',
				'sound'    => 'Microphones & Sound',
			),
			'serviceScheduleKinds'           => array(
				'cart_group'                => array(
					'label'   => 'Cart group',
					'enabled' => true,
				),
				'weekday_group_lead'        => array(
					'label'   => 'Weekday group lead',
					'enabled' => true,
				),
				'first_week_afternoon_lead' => array(
					'label'   => 'First-week afternoon lead',
					'enabled' => true,
				),
			),
			'serviceCartDay'                 => 'saturday',
			'talkReminderLeadDays'           => array( 7, 1 ),
			'supportDigestLeadDays'          => 7,
			'territoryServiceYearStartMonth' => 9,
			'cancellingEventTypes'           => array( 'assembly', 'convention' ),
			'hallCongregations'              => array(),
			'territoryMapDefaultView'        => null,
		);
	}

	/**
	 * Read the complete profile without requiring an interactive user.
	 *
	 * Cron, public forms, and domain rules all need the same values. These rows
	 * are deliberately non-sensitive; malformed or unreadable configuration
	 * fails closed instead of silently applying a different calendar.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When configuration cannot be read safely.
	 */
	public static function values(): array {
		global $wpdb;
		/**
		 * Short-circuit the stored congregation profile with a code-level
		 * partial override. Return null to use the database.
		 *
		 * @param array<string,mixed>|null $override Partial profile override.
		 */
		$override = apply_filters( 'clm_overseer_pre_congregation_profile_values', null );
		if ( null !== $override ) {
			return self::override_values( $override );
		}
		$cache_key = is_object( $wpdb ) ? spl_object_id( $wpdb ) . '|' . (string) ( $wpdb->prefix ?? '' ) : 'missing';
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			throw new \RuntimeException( 'Congregation workflow settings could not be read safely.' );
		}

		$keys = self::KEYS;
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated placeholder list only.
				"SELECT setting_key,setting_value,is_encrypted FROM %i WHERE setting_key IN ($in)",
				Tables::name( 'settings' ),
				...$keys
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation workflow settings could not be read safely.' );
		}

		$out      = self::defaults();
		$explicit = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if ( ! in_array( $key, $keys, true ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				throw new \RuntimeException( 'A congregation workflow setting is not stored safely.' );
			}
			try {
				$decoded          = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 64, JSON_THROW_ON_ERROR );
				$out[ $key ]      = self::validate( $key, $decoded );
				$explicit[ $key ] = true;
			} catch ( \Throwable $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
				throw new \RuntimeException( 'A congregation workflow setting is invalid.', 0, $error );
			}
		}
		$out = self::legacy_circuit_day_fallback( $out, isset( $explicit['circuitVisitMeetingDay'] ) );
		self::assert_invariants( $out );
		self::$cache[ $cache_key ] = $out;
		return $out;
	}

	/**
	 * Validate a code-level partial profile override against reviewed defaults.
	 *
	 * @param mixed $override Filtered partial profile.
	 * @return array<string,mixed> Fully validated profile.
	 * @throws Domain_Error When an override key or value is unsupported.
	 * @throws \RuntimeException When a filter returns an invalid profile.
	 */
	private static function override_values( mixed $override ): array {
		if ( ! is_array( $override ) || ( array_is_list( $override ) && array() !== $override ) ) {
			throw new \RuntimeException( 'Filtered congregation workflow settings are invalid.' );
		}
		$out                  = self::defaults();
		$explicit_circuit_day = array_key_exists( 'circuitVisitMeetingDay', $override );
		foreach ( $override as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				throw new Domain_Error( 'Unknown congregation workflow setting.' );
			}
			$out[ $key ] = self::validate( $key, $value );
		}
		$out = self::legacy_circuit_day_fallback( $out, $explicit_circuit_day );
		self::assert_invariants( $out );
		return $out;
	}

	/**
	 * Keep upgrades readable when a legacy site already met on Tuesday at the
	 * weekend and therefore has no explicit circuit-visit weekday yet.
	 *
	 * New and explicitly saved profiles reject a collision. For a missing new
	 * row only, retaining the ordinary midweek day is the least surprising
	 * non-breaking fallback; the next settings save persists that visible value.
	 *
	 * @param array<string,mixed> $values               Complete profile.
	 * @param bool                $explicit_circuit_day Whether the new key exists.
	 * @return array<string,mixed> Compatibility-normalized profile.
	 */
	public static function legacy_circuit_day_fallback( array $values, bool $explicit_circuit_day ): array {
		if (
			! $explicit_circuit_day
			&& ( $values['circuitVisitMeetingDay'] ?? null ) === ( $values['weekendMeetingDay'] ?? null )
		) {
			$values['circuitVisitMeetingDay'] = $values['midweekMeetingDay'] ?? null;
		}
		return $values;
	}

	/** Clear request-local configuration caches after a write. */
	public static function reset(): void {
		self::$cache = array();
	}

	/**
	 * Validate one profile setting.
	 *
	 * @param string $key   Profile key.
	 * @param mixed  $value Candidate value.
	 * @return mixed Normalized value.
	 * @throws Domain_Error When the key or candidate value is invalid.
	 */
	public static function validate( string $key, mixed $value ): mixed {
		return match ( $key ) {
			'midweekMeetingDay', 'circuitVisitMeetingDay', 'weekendMeetingDay', 'serviceCartDay' => Input::enum( $value, self::WEEKDAYS, $key ),
			'midweekStartTime' => self::time( $value, $key ),
			'congregationName' => Input::text( $value, 160, $key, true ),
			'circuitOverseerName' => Input::text( $value, 190, $key ),
			'defaultCountry' => Input::text( $value, 80, $key ),
			'hallCongregations' => self::validate_hall_congregations( $value ),
			'supportRoles' => self::validate_support_roles( $value ),
			'supportSectionLabels' => self::validate_support_section_labels( $value ),
			'serviceScheduleKinds' => self::validate_service_kinds( $value ),
			'talkReminderLeadDays' => self::validate_reminder_days( $value ),
			'supportDigestLeadDays' => Input::integer( $value, 0, 60, $key ),
			'territoryServiceYearStartMonth' => Input::integer( $value, 1, 12, $key ),
			'cancellingEventTypes' => self::validate_event_types( $value ),
			'territoryMapDefaultView' => self::validate_map_default_view( $value ),
			default => throw new Domain_Error( 'Unknown congregation workflow setting.' ),
		};
	}

	/**
	 * Return stored profile setting keys.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return self::KEYS;
	}

	/**
	 * Validate rules that span independently stored profile settings.
	 *
	 * @param array<string,mixed> $values Complete profile values.
	 * @throws Domain_Error When the combined profile is inconsistent.
	 */
	public static function assert_invariants( array $values ): void {
		$midweek = self::validate( 'midweekMeetingDay', $values['midweekMeetingDay'] ?? null );
		$circuit = self::validate( 'circuitVisitMeetingDay', $values['circuitVisitMeetingDay'] ?? null );
		$weekend = self::validate( 'weekendMeetingDay', $values['weekendMeetingDay'] ?? null );
		if ( $midweek === $weekend ) {
			throw new Domain_Error( 'Midweek and weekend meetings must use different weekdays.', 400, 'meeting_days_overlap' );
		}
		if ( $circuit === $weekend ) {
			throw new Domain_Error( 'Circuit-visit and weekend meetings must use different weekdays.', 400, 'circuit_visit_weekend_overlap' );
		}
	}

	/**
	 * Return an ISO-8601 weekday number (Monday=1).
	 *
	 * @param string $day Validated weekday slug.
	 * @return int ISO-8601 weekday number.
	 * @throws \InvalidArgumentException When the weekday is unknown.
	 */
	public static function weekday_iso( string $day ): int {
		$index = array_search( strtolower( $day ), self::WEEKDAYS, true );
		if ( false === $index ) {
			throw new \InvalidArgumentException( 'Unknown weekday.' );
		}
		return $index + 1;
	}

	/**
	 * Return a display label for a validated weekday slug.
	 *
	 * @param string $day Validated weekday slug.
	 * @return string Display label.
	 * @throws \InvalidArgumentException When the weekday is unknown.
	 */
	public static function weekday_label( string $day ): string {
		self::weekday_iso( $day );
		return ucfirst( strtolower( $day ) );
	}

	/**
	 * Canonicalize availability scope while retaining legacy stored aliases.
	 *
	 * @param string $scope Meeting availability scope.
	 * @return string Canonical scope.
	 * @throws Domain_Error When the scope is unknown.
	 */
	public static function normalize_away_scope( string $scope ): string {
		return match ( strtolower( $scope ) ) {
			'both' => 'both',
			'midweek', 'thursday' => 'midweek',
			'weekend', 'sunday' => 'weekend',
			default => throw new Domain_Error( 'Away period meeting scope is invalid.' ),
		};
	}

	/**
	 * Resolve Monday-start week dates around any strict ISO date.
	 *
	 * The legacy `sunday` key remains an alias for `weekend` so stored clients
	 * and exports can upgrade without an all-at-once data migration.
	 *
	 * @param string $date Strict ISO calendar date.
	 * @return array{start:string,end:string,meeting:string,weekend:string,sunday:string}
	 * @throws \InvalidArgumentException When the date is invalid.
	 */
	public static function week_dates( string $date ): array {
		$anchor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $anchor || $anchor->format( 'Y-m-d' ) !== $date ) {
			throw new \InvalidArgumentException( 'A strict ISO calendar date is required.' );
		}
		$profile = self::values();
		$start   = $anchor->modify( sprintf( '-%d days', (int) $anchor->format( 'N' ) - 1 ) );
		$meeting = $start->modify( sprintf( '+%d days', self::weekday_iso( (string) $profile['midweekMeetingDay'] ) - 1 ) );
		$weekend = $start->modify( sprintf( '+%d days', self::weekday_iso( (string) $profile['weekendMeetingDay'] ) - 1 ) );
		return array(
			'start'   => $start->format( 'Y-m-d' ),
			'end'     => $start->modify( '+6 days' )->format( 'Y-m-d' ),
			'meeting' => $meeting->format( 'Y-m-d' ),
			'weekend' => $weekend->format( 'Y-m-d' ),
			'sunday'  => $weekend->format( 'Y-m-d' ),
		);
	}

	/**
	 * Return configured support-role definitions.
	 *
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When profile settings cannot be read safely.
	 */
	public static function support_roles(): array {
		$value = self::values()['supportRoles'] ?? array();
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Return the configured congregation name, falling back to the WordPress site title.
	 *
	 * @throws \RuntimeException When profile settings cannot be read safely.
	 */
	public static function congregation_name(): string {
		$name = trim( (string) ( self::values()['congregationName'] ?? '' ) );
		if ( '' !== $name ) {
			return $name;
		}
		$fallback = function_exists( 'get_bloginfo' ) ? trim( sanitize_text_field( Input::without_invisible_marks( (string) get_bloginfo( 'name' ), false ) ) ) : '';
		return '' !== $fallback ? self::utf8_prefix( $fallback, 160 ) : 'Congregation';
	}

	/**
	 * Return a character-bounded UTF-8 prefix without cutting a code point.
	 *
	 * @param string $value Validated display text.
	 * @param int    $max   Maximum Unicode characters.
	 */
	private static function utf8_prefix( string $value, int $max ): string {
		return mb_substr( $value, 0, $max );
	}

	/**
	 * Return configured support digest section labels.
	 *
	 * @return array{security:string,sound:string}
	 * @throws \RuntimeException When profile settings cannot be read safely.
	 */
	public static function support_section_labels(): array {
		$value = self::values()['supportSectionLabels'] ?? array();
		return array(
			'security' => (string) ( is_array( $value ) ? ( $value['security'] ?? '' ) : '' ),
			'sound'    => (string) ( is_array( $value ) ? ( $value['sound'] ?? '' ) : '' ),
		);
	}

	/**
	 * Return configured service-schedule definitions.
	 *
	 * @return array<string,array{label:string,enabled:bool}>
	 * @throws \RuntimeException When profile settings cannot be read safely.
	 */
	public static function service_schedule_kinds(): array {
		$value = self::values()['serviceScheduleKinds'] ?? array();
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Build a default support role.
	 *
	 * @param string $label          Display label.
	 * @param string $approval_field Participant approval database field.
	 * @param string $kind           Conflict-family slug.
	 * @param string $section        Digest section slug.
	 * @return array<string,mixed>
	 */
	private static function support_role( string $label, string $approval_field, string $kind, string $section ): array {
		return array(
			'label'         => $label,
			'enabled'       => true,
			'approvalField' => $approval_field,
			'kind'          => $kind,
			'section'       => $section,
			'genders'       => array( 'M' ),
			'meetingScope'  => 'both',
			'cooldownWeeks' => 2,
		);
	}

	/**
	 * Validate a 24-hour local meeting time.
	 *
	 * @param mixed  $value Candidate time.
	 * @param string $key   Diagnostic setting key.
	 * @return string Normalized HH:MM time.
	 * @throws Domain_Error When the value is invalid.
	 */
	private static function time( mixed $value, string $key ): string {
		$value = Input::text( $value, 5, $key, true );
		if ( ! preg_match( '/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validated internal setting key is included in a domain error, not rendered as HTML.
			throw new Domain_Error( $key . ' must use 24-hour HH:MM format.' );
		}
		return $value;
	}

	/**
	 * Validate configured support roles.
	 *
	 * @param mixed $value Candidate roles.
	 * @return array<string,array<string,mixed>>
	 * @throws Domain_Error When a role definition is invalid.
	 */
	private static function validate_support_roles( mixed $value ): array {
		$roles = Input::object( $value );
		if ( count( $roles ) > 32 ) {
			throw new Domain_Error( 'supportRoles has too many items.', 413, 'too_large' );
		}
		if ( ! self::is_associative( $roles ) ) {
			throw new Domain_Error( 'Support roles must be an object keyed by stable role ID.' );
		}
		$approval_fields = array(
			'is_approved_hall_attendant',
			'is_approved_parking_attendant',
			'is_approved_roving_mic',
			'is_approved_platform',
			'is_approved_sound_control',
		);
		$out             = array();
		$casefolded_ids  = array();
		$legacy_by_fold  = array_combine(
			array_map( 'strtolower', self::LEGACY_SUPPORT_ROLE_IDS ),
			self::LEGACY_SUPPORT_ROLE_IDS
		);
		foreach ( $roles as $key => $raw ) {
			if ( ! is_string( $key ) || ! preg_match( '/\A[a-z][A-Za-z0-9]{0,39}\z/', $key ) ) {
				throw new Domain_Error( 'Each support role needs a stable alphanumeric role ID.' );
			}
			$folded = strtolower( $key );
			if ( isset( $casefolded_ids[ $folded ] ) ) {
				throw new Domain_Error( 'Support role IDs must be unique without regard to letter case.' );
			}
			if ( isset( $legacy_by_fold[ $folded ] ) && $legacy_by_fold[ $folded ] !== $key ) {
				throw new Domain_Error( 'A shipped support role ID must use its original letter case.' );
			}
			if ( ! isset( $legacy_by_fold[ $folded ] ) && strtolower( $key ) !== $key ) {
				throw new Domain_Error( 'Custom support role IDs must use lowercase letters and numbers.' );
			}
			$casefolded_ids[ $folded ] = true;
			if ( ! is_array( $raw ) ) {
				throw new Domain_Error( 'Each support role must be an object.' );
			}
			Input::assert_exact_keys( $raw, array( 'label', 'enabled', 'approvalField', 'kind', 'section', 'genders', 'meetingScope', 'cooldownWeeks' ), 'support role' );
			$genders    = Input::array( $raw['genders'] ?? null, 2, 'support role genders' );
			$gender_map = array();
			foreach ( $genders as $gender ) {
				$gender_map[ Input::enum( $gender, array( 'M', 'F' ), 'support role gender' ) ] = true;
			}
			if ( ! $gender_map ) {
				throw new Domain_Error( 'Each support role must allow at least one gender.' );
			}
			$kind = Input::text( $raw['kind'] ?? '', 40, 'support role kind', true );
			if ( ! preg_match( '/\A[a-z][a-z0-9_-]{0,39}\z/', $kind ) ) {
				throw new Domain_Error( 'Support role kind must be a stable lowercase slug.' );
			}
			$out[ $key ] = array(
				'label'         => Input::text( $raw['label'] ?? '', 80, 'support role label', true ),
				'enabled'       => Input::boolean( $raw['enabled'] ?? null, 'support role enabled' ),
				'approvalField' => Input::enum( $raw['approvalField'] ?? '', $approval_fields, 'support role approval field' ),
				'kind'          => $kind,
				'section'       => Input::enum( $raw['section'] ?? '', array( 'security', 'sound' ), 'support role section' ),
				'genders'       => array_keys( $gender_map ),
				'meetingScope'  => Input::enum( $raw['meetingScope'] ?? '', array( 'midweek', 'weekend', 'both' ), 'support role meeting scope' ),
				'cooldownWeeks' => Input::integer( $raw['cooldownWeeks'] ?? null, 0, 12, 'support role cooldown weeks' ),
			);
		}
		if ( ! $out ) {
			throw new Domain_Error( 'At least one support role definition is required; disable roles instead of deleting every definition.' );
		}
		return $out;
	}

	/**
	 * Validate stable support-section display labels.
	 *
	 * @param mixed $value Candidate labels.
	 * @return array{security:string,sound:string}
	 * @throws Domain_Error When labels are missing or invalid.
	 */
	private static function validate_support_section_labels( mixed $value ): array {
		$labels = Input::object( $value );
		Input::assert_exact_keys( $labels, array( 'security', 'sound' ), 'support section labels' );
		return array(
			'security' => Input::text( $labels['security'] ?? '', 80, 'security support section label', true ),
			'sound'    => Input::text( $labels['sound'] ?? '', 80, 'sound support section label', true ),
		);
	}

	/**
	 * Validate service-schedule labels and enabled states.
	 *
	 * @param mixed $value Candidate service kinds.
	 * @return array<string,array{label:string,enabled:bool}>
	 * @throws Domain_Error When a service kind definition is invalid.
	 */
	private static function validate_service_kinds( mixed $value ): array {
		$definitions = Input::object( $value );
		if ( count( $definitions ) > 3 ) {
			throw new Domain_Error( 'serviceScheduleKinds has too many items.', 413, 'too_large' );
		}
		$allowed = array_keys( self::defaults()['serviceScheduleKinds'] );
		if ( array_diff( array_keys( $definitions ), $allowed ) || array_diff( $allowed, array_keys( $definitions ) ) ) {
			throw new Domain_Error( 'Service schedule kinds must contain exactly the three stable preset IDs.' );
		}
		$out = array();
		foreach ( $allowed as $key ) {
			$raw = $definitions[ $key ];
			if ( ! is_array( $raw ) ) {
				throw new Domain_Error( 'Each service schedule kind must be an object.' );
			}
			Input::assert_exact_keys( $raw, array( 'label', 'enabled' ), 'service schedule kind' );
			$out[ $key ] = array(
				'label'   => Input::text( $raw['label'] ?? '', 80, 'service schedule kind label', true ),
				'enabled' => Input::boolean( $raw['enabled'] ?? null, 'service schedule kind enabled' ),
			);
		}
		return $out;
	}

	/**
	 * Validate the two reminder lead days.
	 *
	 * @param mixed $value Candidate reminder lead days.
	 * @return array{0:int,1:int}
	 * @throws Domain_Error When the lead-day pair is invalid.
	 */
	private static function validate_reminder_days( mixed $value ): array {
		$days = Input::array( $value, 2, 'talkReminderLeadDays' );
		if ( 2 !== count( $days ) ) {
			throw new Domain_Error( 'Exactly two public-talk reminder lead days are required.' );
		}
		$normalized = array_map( static fn( mixed $day ): int => Input::integer( $day, 0, 60, 'talk reminder lead day' ), $days );
		$normalized = array_values( array_unique( $normalized ) );
		if ( 2 !== count( $normalized ) ) {
			throw new Domain_Error( 'Public-talk reminder lead days must be different.' );
		}
		rsort( $normalized, SORT_NUMERIC );
		return array( $normalized[0], $normalized[1] );
	}

	/**
	 * Validate event types which cancel a whole schedule week.
	 *
	 * Circuit visits are deliberately accepted as a legacy stored value and then
	 * omitted. They reschedule the midweek meeting to the configured
	 * circuit-visit weekday (Tuesday by default); they never cancel it.
	 * Normalizing here makes old settings safe immediately and lets the next
	 * settings save remove the obsolete value from storage.
	 *
	 * @param mixed $value Candidate cancelling event types.
	 * @return list<string>
	 * @throws Domain_Error When an event type is invalid.
	 */
	private static function validate_event_types( mixed $value ): array {
		$types     = Input::array( $value, 6, 'cancellingEventTypes' );
		$requested = array();
		foreach ( $types as $type ) {
			$requested[ Input::enum( $type, Events::TYPES, 'cancelling event type' ) ] = true;
		}
		$out = array();
		foreach ( array( 'assembly', 'convention', 'memorial', 'branch-visit', 'other' ) as $type ) {
			if ( isset( $requested[ $type ] ) ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * Validate the other congregations that use the Kingdom Hall, in order.
	 *
	 * Each has a stable ID (the hall rota stores it) and a name of up to 120
	 * characters. Names are unique, ignoring case, so a rota can always tell
	 * them apart. Settings::put() gives a new entry its ID before it reaches
	 * this check; see Hall_Duties::settle_congregations().
	 *
	 * @param mixed $value Candidate list.
	 * @return list<array{id:int,name:string}>
	 * @throws Domain_Error When an entry is invalid, repeated, or there are too many.
	 */
	private static function validate_hall_congregations( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'The congregations at the hall must be a list.', 400, 'invalid_hall_congregations' );
		}
		if ( count( $value ) > self::MAX_HALL_CONGREGATIONS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'List up to %d other congregations at the hall.', self::MAX_HALL_CONGREGATIONS ), 400, 'too_many_hall_congregations' );
		}
		$entries = $value;
		$out     = array();
		$ids     = array();
		$names   = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || array_is_list( $entry ) ) {
				throw new Domain_Error( 'Each congregation at the hall needs an ID and a name.', 400, 'invalid_hall_congregations' );
			}
			Input::assert_exact_keys( $entry, array( 'id', 'name' ), 'congregation at the hall' );
			$id   = Input::integer( $entry['id'] ?? null, 1, self::MAX_HALL_CONGREGATION_ID, 'congregation ID' );
			$name = Input::text( $entry['name'] ?? null, self::HALL_CONGREGATION_NAME_MAX_CHARS, 'Congregation name', true );
			$key  = mb_strtolower( $name, 'UTF-8' );
			if ( isset( $ids[ $id ] ) ) {
				throw new Domain_Error( 'Each congregation at the hall needs its own ID.', 400, 'invalid_hall_congregations' );
			}
			if ( isset( $names[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( sprintf( '%s is listed twice. Give each congregation at the hall a different name.', $name ), 400, 'duplicate_hall_congregation' );
			}
			$ids[ $id ]    = true;
			$names[ $key ] = true;
			$out[]         = array(
				'id'   => $id,
				'name' => $name,
			);
		}
		return $out;
	}

	/**
	 * Validate the territory map's optional starting view.
	 *
	 * Null means "not configured", so the map opens on a neutral world view.
	 * The ranges match what the territory map can draw: Web Mercator stops near
	 * 85 degrees of latitude and the editor zooms between 2 and 19. Pasted
	 * coordinates often carry far more digits than a map needs, so they are
	 * rounded to six decimal places (about 0.1 m) instead of being rejected.
	 *
	 * @param mixed $value Candidate starting view.
	 * @return array{lat:float,lng:float,zoom:int}|null
	 * @throws Domain_Error When the view is incomplete or out of range.
	 */
	private static function validate_map_default_view( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			throw new Domain_Error( 'The territory map starting view must be an object with latitude, longitude, and zoom.' );
		}
		Input::assert_exact_keys( $value, array( 'lat', 'lng', 'zoom' ), 'territory map starting view' );
		foreach ( array( 'lat', 'lng', 'zoom' ) as $required ) {
			if ( ! array_key_exists( $required, $value ) ) {
				throw new Domain_Error( 'The territory map starting view needs a latitude, a longitude, and a zoom level.' );
			}
		}
		return array(
			'lat'  => self::map_coordinate( $value['lat'], 85.0, 'Territory map latitude' ),
			'lng'  => self::map_coordinate( $value['lng'], 180.0, 'Territory map longitude' ),
			'zoom' => Input::integer( $value['zoom'], 2, 19, 'Territory map zoom level' ),
		);
	}

	/**
	 * Validate one finite coordinate within a symmetric range.
	 *
	 * @param mixed  $value Candidate coordinate.
	 * @param float  $limit Inclusive absolute limit.
	 * @param string $field Field label for the error.
	 * @return float Coordinate rounded to six decimal places.
	 * @throws Domain_Error When the coordinate is not a number in range.
	 */
	private static function map_coordinate( mixed $value, float $limit, string $field ): float {
		$candidate = is_string( $value ) ? trim( $value ) : $value;
		if ( is_bool( $candidate ) || ! is_numeric( $candidate ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field label in a JSON domain error, not rendered as HTML.
			throw new Domain_Error( $field . ' must be a number.' );
		}
		$number = (float) $candidate;
		if ( ! is_finite( $number ) || $number < -$limit || $number > $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field label in a JSON domain error, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be between %s and %s.', $field, (string) -$limit, (string) $limit ) );
		}
		return round( $number, 6 ) + 0.0;
	}

	/**
	 * Determine whether an array has string/object keys.
	 *
	 * @param array<mixed> $value Candidate array.
	 * @return bool Whether the array is associative.
	 */
	private static function is_associative( array $value ): bool {
		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}
}

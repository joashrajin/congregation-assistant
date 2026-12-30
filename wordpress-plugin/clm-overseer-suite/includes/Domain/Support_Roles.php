<?php
/**
 * Congregation-configured support-role registry.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep support-role policy in one place while retaining legacy stored IDs.
 *
 * @phpstan-type RoleDefinition array{label:string,enabled:bool,approvalField:string,kind:string,section:string,genders:list<string>,meetingScope:string,cooldownWeeks:int}
 * @phpstan-type DigestSection array{label:string,roles:array<string,string>}
 */
final class Support_Roles {
	/**
	 * Return every configured role plus disabled definitions for omitted legacy IDs.
	 *
	 * A saved legacy assignment must remain understandable and clearable after its
	 * role is removed from configuration. Omitted legacy roles therefore keep
	 * their historical policy metadata but can never receive a new assignment.
	 *
	 * @return array<string,array<string,mixed>>
	 * @phpstan-return array<string,RoleDefinition>
	 */
	public static function all(): array {
		$configured = Congregation_Profile::support_roles();
		$defaults   = Congregation_Profile::defaults()['supportRoles'] ?? array();
		foreach ( is_array( $defaults ) ? $defaults : array() as $role => $definition ) {
			if ( isset( $configured[ $role ] ) || ! is_array( $definition ) ) {
				continue;
			}
			$definition['enabled'] = false;
			$configured[ $role ]   = $definition;
		}
		return $configured;
	}

	/**
	 * Return enabled roles in operator-configured order.
	 *
	 * @return array<string,array<string,mixed>>
	 * @phpstan-return array<string,RoleDefinition>
	 */
	public static function enabled(): array {
		return array_filter(
			Congregation_Profile::support_roles(),
			static fn( array $definition ): bool => true === ( $definition['enabled'] ?? false )
		);
	}

	/**
	 * Return one stored-role definition, including disabled legacy fallbacks.
	 *
	 * @param string $role Stable stored role ID.
	 * @return array<string,mixed>|null
	 * @phpstan-return RoleDefinition|null
	 */
	public static function definition( string $role ): ?array {
		$roles = self::all();
		return isset( $roles[ $role ] ) ? $roles[ $role ] : null;
	}

	/**
	 * Return one role only when it is currently enabled.
	 *
	 * @param string $role Stable stored role ID.
	 * @return array<string,mixed>|null
	 * @phpstan-return RoleDefinition|null
	 */
	public static function enabled_definition( string $role ): ?array {
		$roles = self::enabled();
		return isset( $roles[ $role ] ) ? $roles[ $role ] : null;
	}

	/**
	 * Whether a role may receive a new assignment.
	 *
	 * @param string $role Stable stored role ID.
	 */
	public static function is_enabled( string $role ): bool {
		return null !== self::enabled_definition( $role );
	}

	/**
	 * Validate a stable stored role ID without requiring it to remain enabled.
	 *
	 * @param mixed $value Candidate role identifier.
	 * @throws Domain_Error When the candidate is not a stable role identifier.
	 */
	public static function stored_id( mixed $value ): string {
		$role = Input::text( $value, 40, 'role', true );
		if ( 1 !== preg_match( '/\A[a-z][A-Za-z0-9]{0,39}\z/', $role ) ) {
			throw new Domain_Error( 'Support role is invalid.' );
		}
		return $role;
	}

	/**
	 * Return role labels in enabled display order.
	 *
	 * @return array<string,string>
	 */
	public static function enabled_labels(): array {
		$out = array();
		foreach ( self::enabled() as $role => $definition ) {
			$out[ $role ] = (string) $definition['label'];
		}
		return $out;
	}

	/**
	 * Return roster labels for enabled roles and saved disabled roles.
	 *
	 * Enabled roles stay first in configured order so current exports retain their
	 * familiar layout. A disabled role is appended only when the selected data
	 * still contains a saved duty; unknown legacy IDs remain visible by ID.
	 *
	 * @param string[] $stored_roles Role IDs found in the selected saved rows.
	 * @phpstan-param list<string> $stored_roles
	 * @return array<string,string>
	 */
	public static function roster_labels( array $stored_roles ): array {
		$labels    = self::enabled_labels();
		$requested = array_fill_keys( $stored_roles, true );
		foreach ( self::all() as $role => $definition ) {
			if ( isset( $requested[ $role ] ) && ! isset( $labels[ $role ] ) ) {
				$labels[ $role ] = (string) $definition['label'] . ' (disabled)';
			}
			unset( $requested[ $role ] );
		}
		ksort( $requested, SORT_STRING );
		foreach ( array_keys( $requested ) as $role ) {
			$labels[ $role ] = $role . ' (disabled)';
		}
		return $labels;
	}

	/**
	 * Return configured digest sections plus saved disabled roles.
	 *
	 * Empty sections remain known so persisted section preferences continue to
	 * validate when an operator temporarily disables every role in one section.
	 * Disabled definitions appear only when that exact role remains assigned in
	 * the digest snapshot, and are explicitly marked as disabled.
	 *
	 * @param string[] $stored_roles Role IDs found in the selected saved rows.
	 * @phpstan-param list<string> $stored_roles
	 * @return array<string,array{label:string,roles:array<string,string>}>
	 * @phpstan-return array<string,DigestSection>
	 */
	public static function digest_sections( array $stored_roles = array() ): array {
		$sections = array();
		foreach ( Congregation_Profile::support_section_labels() as $key => $label ) {
			$sections[ $key ] = array(
				'label' => $label,
				'roles' => array(),
			);
		}
		$requested = array_fill_keys( $stored_roles, true );
		foreach ( self::all() as $role => $definition ) {
			$section = (string) $definition['section'];
			$enabled = true === $definition['enabled'];
			if ( isset( $sections[ $section ] ) && ( $enabled || isset( $requested[ $role ] ) ) ) {
				$sections[ $section ]['roles'][ $role ] = (string) $definition['label'] . ( $enabled ? '' : ' (disabled)' );
			}
			unset( $requested[ $role ] );
		}
		if ( $requested ) {
			ksort( $requested, SORT_STRING );
			$sections['removed'] = array(
				'label' => 'Removed roles',
				'roles' => array(),
			);
			foreach ( array_keys( $requested ) as $role ) {
				$sections['removed']['roles'][ $role ] = $role . ' (removed from configuration)';
			}
		}
		return $sections;
	}

	/**
	 * Return stable digest section keys.
	 *
	 * @return list<string>
	 */
	public static function digest_section_keys(): array {
		return array_keys( Congregation_Profile::support_section_labels() );
	}

	/**
	 * Whether a stored role applies to one meeting scope.
	 *
	 * Unknown historical role IDs are treated conservatively as applying to both
	 * meetings so removing configuration cannot silently weaken conflict checks.
	 *
	 * @param string $role  Stable stored role ID.
	 * @param string $scope Meeting scope to test.
	 * @throws \InvalidArgumentException When the meeting scope is unknown.
	 */
	public static function applies_to( string $role, string $scope ): bool {
		if ( ! in_array( $scope, array( 'midweek', 'weekend' ), true ) ) {
			throw new \InvalidArgumentException( 'Unknown support-role meeting scope.' );
		}
		$definition = self::definition( $role );
		if ( null === $definition ) {
			return true;
		}
		return 'both' === $definition['meetingScope'] || $scope === $definition['meetingScope'];
	}

	/**
	 * Return stored role IDs applicable to one meeting scope.
	 *
	 * Disabled roles remain included because an existing saved assignment still
	 * represents a real duty until an overseer explicitly clears it.
	 *
	 * @param string $scope Meeting scope to test.
	 * @return list<string>
	 * @throws \InvalidArgumentException When the meeting scope is unknown.
	 */
	public static function applicable_stored_ids( string $scope ): array {
		$out = array();
		foreach ( array_keys( self::all() ) as $role ) {
			if ( self::applies_to( $role, $scope ) ) {
				$out[] = $role;
			}
		}
		return $out;
	}

	/**
	 * Largest configured cooldown, used to bound history reads.
	 */
	public static function max_cooldown_weeks(): int {
		$maximum = 0;
		foreach ( self::all() as $definition ) {
			$maximum = max( $maximum, (int) $definition['cooldownWeeks'] );
		}
		return $maximum;
	}
}

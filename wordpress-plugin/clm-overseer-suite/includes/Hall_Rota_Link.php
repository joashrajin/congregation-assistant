<?php
/**
 * The hall rota's view-only link.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * A link that shows the hall's cleaning and gardening rota to congregations
 * that have no site of their own yet: https://<site>/clm/hall-rota/#k=<key>.
 *
 * The page shows congregation names and dates only, never group names or
 * anyone's name. The key is an unsigned capability: whoever has the link can
 * read the rota, so it is 256 random bits, kept encrypted in the settings
 * table, compared in constant time, and it sits after "#", so it never
 * reaches the web server's logs or another site's Referer header. The
 * Coordinator (support roster) turns it on, renews it (the old link stops
 * working) or turns it off; it does not expire on its own. Cleaning
 * coordinators may see and copy it in the Hall Cleaning screen.
 */
final class Hall_Rota_Link {
	/** Settings row holding the encrypted key. */
	public const SETTING_KEY = 'hallRotaLink';

	/** A key is 32 random bytes, base64url without padding. */
	public const KEY_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

	/** Weeks the page shows, from this week. */
	public const WEEKS = 26;

	/** Encryption purpose of the stored key. */
	private const PURPOSE = 'setting.private';

	/**
	 * The link as WordPress shows it to hall editors, or null when it is off.
	 *
	 * A stored key that can no longer be read (say, after the site's data key
	 * changed) shows as off, so the Hall Cleaning screen still opens and the
	 * Coordinator can turn on a new link; the failure is logged.
	 *
	 * @return array{url:string,createdAt:string}|null
	 */
	public static function status(): ?array {
		try {
			$stored = self::stored();
		} catch ( \RuntimeException ) {
			do_action( 'clm_overseer_internal_error', 'hall_rota_link', 'stored_link_unreadable' );
			return null;
		}
		if ( null === $stored ) {
			return null;
		}
		return array(
			'url'       => Participant_Web_App::hall_rota_url() . '#k=' . $stored['key'],
			'createdAt' => $stored['createdAt'],
		);
	}

	/**
	 * Turn the link on, or renew it: a new key replaces the old one, which
	 * stops working at once. Only the Coordinator may.
	 *
	 * @return array{url:string,createdAt:string}
	 * @throws Domain_Error When the signed-in account is not the Coordinator.
	 * @throws \RuntimeException When the key cannot be stored safely.
	 */
	public static function renew(): array {
		self::require_coordinator();
		global $wpdb;
		$key     = Base64Url::encode( random_bytes( 32 ) );
		$created = Input::now();
		$table   = Tables::name( 'settings' );
		Db::transaction(
			static function () use ( $wpdb, $table, $key, $created ): void {
				Db::clear_error();
				$previous = $wpdb->get_var( $wpdb->prepare( 'SELECT setting_key FROM %i WHERE setting_key = %s FOR UPDATE', $table, self::SETTING_KEY ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The view-only link could not be read safely.' );
				}
				$encoded = Settings::stored_json(
					array(
						'key'       => $key,
						'createdAt' => $created,
					)
				);
				$stored  = Crypto::encrypt( $encoded, self::PURPOSE, self::SETTING_KEY, null );
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by) VALUES (%s, %s, 1, %s, %s, %d) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted), key_id = VALUES(key_id), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
							$table,
							self::SETTING_KEY,
							$stored,
							Crypto::key_id(),
							$created,
							get_current_user_id()
						)
					),
					'The view-only link could not be saved.'
				);
				Security::require_audit( null === $previous ? 'hall_duties.view_link_on' : 'hall_duties.view_link_renewed', 'hall_duties', 'view_link' );
			}
		);
		return array(
			'url'       => Participant_Web_App::hall_rota_url() . '#k=' . $key,
			'createdAt' => $created,
		);
	}

	/**
	 * Turn the link off. Only the Coordinator may.
	 *
	 * @throws Domain_Error When the signed-in account is not the Coordinator.
	 * @throws \RuntimeException When the link cannot be removed safely.
	 */
	public static function turn_off(): void {
		self::require_coordinator();
		global $wpdb;
		$table = Tables::name( 'settings' );
		Db::transaction(
			static function () use ( $wpdb, $table ): void {
				Db::clear_error();
				$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE setting_key = %s', $table, self::SETTING_KEY ) );
				if ( false === $removed || Db::has_error() ) {
					throw new \RuntimeException( 'The view-only link could not be turned off.' );
				}
				if ( $removed > 0 ) {
					Security::require_audit( 'hall_duties.view_link_off', 'hall_duties', 'view_link' );
				}
			}
		);
	}

	/**
	 * The rota for whoever holds the link: congregation names and dates only.
	 *
	 * @param array<string,mixed> $input Exactly `key`.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the key is malformed, renewed or turned off.
	 */
	public static function view( array $input ): array {
		Input::assert_exact_keys( $input, array( 'key' ), 'hall rota' );
		$key = $input['key'] ?? null;
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new Domain_Error( 'This link is incomplete. Ask whoever sent it for the link again.', 404, 'hall_rota_link_invalid' );
		}
		$stored = self::stored();
		if ( null === $stored || ! hash_equals( $stored['key'], $key ) ) {
			throw new Domain_Error( 'This link has been turned off or replaced. Ask whoever sent it for the new link.', 404, 'hall_rota_link_invalid' );
		}
		return Hall_Duties::rota( null, self::WEEKS );
	}

	/**
	 * Whether the signed-in account may turn the link on, renew it or turn it off.
	 */
	public static function current_user_can_manage(): bool {
		return Security::can( Capabilities::MANAGE_SUPPORT_ROSTER );
	}

	/**
	 * The stored key, or null when the link is off.
	 *
	 * @return array{key:string,createdAt:string}|null
	 * @throws \RuntimeException When the stored link cannot be read safely.
	 */
	private static function stored(): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s', Tables::name( 'settings' ), self::SETTING_KEY ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The view-only link could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		try {
			if ( 1 !== (int) ( $row['is_encrypted'] ?? 0 ) ) {
				throw new \RuntimeException( 'The view-only link is not stored safely.' );
			}
			$decoded = json_decode( Crypto::decrypt( (string) $row['setting_value'], self::PURPOSE, self::SETTING_KEY, null ), true, 4, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'The view-only link could not be read safely.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal text.
		}
		$key     = is_array( $decoded ) ? ( $decoded['key'] ?? null ) : null;
		$created = is_array( $decoded ) ? ( $decoded['createdAt'] ?? null ) : null;
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || ! is_string( $created ) ) {
			throw new \RuntimeException( 'The view-only link is not stored safely.' );
		}
		return array(
			'key'       => $key,
			'createdAt' => $created,
		);
	}

	/**
	 * Only the Coordinator (support roster) controls the link.
	 *
	 * @throws Domain_Error When the signed-in account is not the Coordinator.
	 */
	private static function require_coordinator(): void {
		if ( ! self::current_user_can_manage() ) {
			throw new Domain_Error( 'Only the Coordinator can turn the view-only link on, renew it or turn it off.', 403, 'forbidden' );
		}
	}
}

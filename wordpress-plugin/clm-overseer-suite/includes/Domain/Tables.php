<?php
/**
 * Domain table-name helper.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds plugin-owned table names from fixed internal suffixes. */
final class Tables {
	/**
	 * Return a prefixed plugin table name.
	 *
	 * @param string $suffix Internal lowercase table suffix.
	 * @throws \InvalidArgumentException When the suffix is not an identifier.
	 */
	public static function name( string $suffix ): string {
		global $wpdb;
		if ( ! preg_match( '/^[a-z0-9_]+$/', $suffix ) ) {
			throw new \InvalidArgumentException( 'Invalid table suffix.' );
		}
		return $wpdb->prefix . 'clm_' . $suffix;
	}
}

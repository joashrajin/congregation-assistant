<?php
/**
 * Sensitive-access domain exception.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Preserves the original WordPress error from a browser-session check. */
final class Sensitive_Domain_Error extends \RuntimeException {
	/**
	 * Create an exception from a WordPress error.
	 *
	 * @param \WP_Error $wp_error Sensitive-access error.
	 */
	public function __construct( private readonly \WP_Error $wp_error ) {
		parent::__construct( $wp_error->get_error_message() );
	}

	/** Return the original WordPress error. */
	public function wp_error(): \WP_Error {
		return $this->wp_error;
	}
}

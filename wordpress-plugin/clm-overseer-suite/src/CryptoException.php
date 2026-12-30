<?php
/**
 * Exception raised for cryptographic configuration and operation failures.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Represents a privacy-safe cryptographic failure. */
final class CryptoException extends \RuntimeException {
}

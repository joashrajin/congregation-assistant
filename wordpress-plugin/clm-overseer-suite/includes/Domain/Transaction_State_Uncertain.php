<?php
/**
 * Signals that a failed transaction could not prove rollback completion.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never convert this failure into a retry-safe response: database state may
 * already contain some or all of the attempted transaction.
 */
final class Transaction_State_Uncertain extends \RuntimeException {
}

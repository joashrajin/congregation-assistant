<?php
/**
 * Domain-layer request exception.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries a stable REST status and machine-readable error code. */
final class Domain_Error extends \RuntimeException {
	/**
	 * Create a domain exception.
	 *
	 * @param string              $message    Safe client-facing message.
	 * @param int                 $status     HTTP response status.
	 * @param string              $error_code Stable machine-readable code.
	 * @param array<string,mixed> $data       Optional structured REST error data.
	 */
	public function __construct(
		string $message,
		private readonly int $status = 400,
		private readonly string $error_code = 'invalid_request',
		private readonly array $data = array()
	) {
		parent::__construct( $message );
	}

	/** Return the intended HTTP response status. */
	public function status(): int {
		return $this->status;
	}

	/** Return the stable machine-readable error code. */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Return any structured REST error data attached to this exception.
	 *
	 * @return array<string,mixed>
	 */
	public function data(): array {
		return $this->data;
	}
}

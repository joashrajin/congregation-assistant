<?php
/**
 * Structured post-decryption validation exception for public forms.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries a safe map of public form field names to plain-language validation messages. */
final class Public_Form_Validation_Error extends \RuntimeException {
	/**
	 * Safe map of form field names to plain-language validation messages.
	 *
	 * @var array<string,string>
	 */
	private array $fields;

	/**
	 * Create a structured validation exception.
	 *
	 * @param array<string,string> $fields  Map of form field names to plain-language messages.
	 * @param string               $message Optional summary message.
	 */
	public function __construct( array $fields, string $message = '' ) {
		$this->fields = $fields;
		parent::__construct( $message );
	}

	/**
	 * Return the map of failing field names to plain-language messages.
	 *
	 * @return array<string,string>
	 */
	public function fields(): array {
		return $this->fields;
	}
}

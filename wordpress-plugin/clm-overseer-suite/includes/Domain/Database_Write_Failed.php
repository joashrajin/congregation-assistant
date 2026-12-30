<?php
/**
 * Database write failure with a privacy-safe cause.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A failed database write, with its cause captured as a category while wpdb
 * still holds it. A rollback clears wpdb's error before any handler runs, so
 * without this every refused query, deadlock and lost connection looked the
 * same. The category never holds the database's error text, which can quote
 * row data.
 */
final class Database_Write_Failed extends \RuntimeException {
	/**
	 * Cause category, such as wpdb_refused or mysql_1213.
	 *
	 * @var string
	 */
	private string $category;

	/**
	 * Create the failure.
	 *
	 * @param string $message  Internal failure message.
	 * @param string $category Cause category from Db::failure_category().
	 */
	public function __construct( string $message, string $category ) {
		parent::__construct( $message );
		$this->category = $category;
	}

	/** The privacy-safe cause category. */
	public function category(): string {
		return $this->category;
	}
}

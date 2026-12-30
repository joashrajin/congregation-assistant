<?php
/**
 * PHPStan signatures for the small WP-CLI surface used by this plugin.
 *
 * This development-only stub is excluded from production archives.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace {
	/** Minimal WP-CLI command-registration and output API. */
	final class WP_CLI {
		/**
		 * Register a command.
		 *
		 * @param string                $name     Command name.
		 * @param callable|string     $callable Command callback.
		 * @param array<string,mixed> $args     Registration metadata.
		 */
		public static function add_command( string $name, callable|string $callable, array $args = array() ): bool {}

		/** Write one informational line to standard output. */
		public static function line( string $message = '' ): void {}

		/** Report successful command completion. */
		public static function success( string $message ): void {}

		/** Write a non-fatal warning to standard error. */
		public static function warning( string $message ): void {}

		/** Terminate a command with a safe error. */
		public static function error( string $message ): never {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * Render rows in a selected WP-CLI format.
	 *
	 * @param string               $format Output format.
	 * @param iterable<mixed>      $items  Rows to render.
	 * @param array<int,string>    $fields Ordered fields.
	 */
	function format_items( string $format, iterable $items, array $fields ): void {}
}

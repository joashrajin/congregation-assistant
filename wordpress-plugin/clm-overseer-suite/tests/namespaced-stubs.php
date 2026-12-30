<?php
/**
 * Function stubs that must live inside the plugin namespace.
 *
 * PHP resolves an unqualified call such as header() against the calling
 * namespace before the global one, so defining header() here lets a test assert
 * exactly which response headers a plugin class emitted. Under CLI the real
 * header() is a no-op, so capturing changes nothing else.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

/**
 * Record a response header instead of sending it.
 *
 * @param string $header        Full header line.
 * @param bool   $replace       Ignored; kept for signature parity.
 * @param int    $response_code Ignored; kept for signature parity.
 */
function header(string $header, bool $replace = true, int $response_code = 0): void {
	unset($replace, $response_code);
	$GLOBALS['clm_test_sent_headers'][] = $header;
}

/**
 * Remove captured response headers using PHP's case-insensitive name rules.
 */
function header_remove(?string $name = null): void {
	if (null === $name) {
		$GLOBALS['clm_test_sent_headers'] = array();
		return;
	}
	$needle = strtolower($name) . ':';
	$GLOBALS['clm_test_sent_headers'] = array_values(
		array_filter(
			$GLOBALS['clm_test_sent_headers'],
			static fn (string $header): bool => ! str_starts_with(strtolower($header), $needle)
		)
	);
}

/**
 * Delegate readability checks except for paths a behavioral test blocks.
 *
 * @param string $filename Filesystem path.
 */
function is_readable(string $filename): bool {
	$blocked = $GLOBALS['clm_test_unreadable_paths'] ?? array();
	return ! in_array($filename, is_array($blocked) ? $blocked : array(), true)
		&& \is_readable($filename);
}

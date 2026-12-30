<?php

declare(strict_types=1);

if (! function_exists('dbDelta')) {
	/** @param string[] $queries */
	function dbDelta(array $queries): array {
		$GLOBALS['clm_test_dbdelta_queries'] = $queries;
		throw new RuntimeException('clm-test-dbdelta-captured');
	}
}

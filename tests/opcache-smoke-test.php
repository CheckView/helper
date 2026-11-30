<?php
/**
 * Checks checkview_opcache_api_allowed() against real OPcache.
 *
 * opcache-restrict-test.php stubs the OPcache API; this one asks PHP itself.
 * For one restrict_api value per run, it calls the real opcache_invalidate()
 * and asserts that PHP warned exactly when the helper's rule says the API is
 * refused. CI runs it twice (see .github/workflows/pr.yml):
 *
 *     php -d opcache.enable_cli=1 -d opcache.restrict_api=/nonexistent/ tests/opcache-smoke-test.php
 *     php -d opcache.enable_cli=1 -d opcache.restrict_api="$PWD/tests/" tests/opcache-smoke-test.php
 *
 * Exits non-zero when PHP and the rule disagree, and skips (exit 0) when
 * OPcache is not loaded.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script; not shipped (see .distignore).

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

if ( ! function_exists( 'opcache_invalidate' ) ) {
	echo "skip - OPcache is not loaded\n";
	exit( 0 );
}

$source = file_get_contents( __DIR__ . '/../checkview.php' );
if ( ! preg_match( '/function checkview_opcache_api_allowed\(.*?\n}\n/s', $source, $m ) ) {
	echo "FAIL - checkview_opcache_api_allowed() not found in checkview.php\n";
	exit( 1 );
}
eval( $m[0] );

// The helper's input, prepared as checkview_invalidate_opcache() does under the CLI.
$script   = (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' );
$real     = realpath( $script );
$script   = false !== $real ? $real : $script;
$restrict = (string) ini_get( 'opcache.restrict_api' );
$expected = checkview_opcache_api_allowed( $restrict, $script );

$warned = false;
set_error_handler(
	function ( $errno, $message ) use ( &$warned ) {
		if ( false !== strpos( $message, 'restrict_api' ) ) {
			$warned = true;
		}
		return true;
	}
);
opcache_invalidate( __FILE__, true );
restore_error_handler();

$allowed = ! $warned;
$label   = sprintf( 'restrict_api "%s", script "%s": PHP %s, rule %s', $restrict, $script, $allowed ? 'allowed' : 'refused', $expected ? 'allows' : 'refuses' );
if ( $allowed === $expected ) {
	echo "ok   - $label\n";
	exit( 0 );
}
echo "FAIL - $label\n";
exit( 1 );

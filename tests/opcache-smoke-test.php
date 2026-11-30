<?php
/**
 * Checks checkview_opcache_api_allowed() against real OPcache.
 *
 * opcache-restrict-test.php stubs the OPcache API; this one asks PHP itself.
 * For one restrict_api value per run, it calls the real opcache_invalidate()
 * and asserts that both PHP and the helper's rule give the expected outcome
 * (the first argument: allowed or refused). CI runs it three ways (see
 * .github/workflows/pr.yml):
 *
 *     php -d opcache.enable_cli=1 -d opcache.restrict_api=/nonexistent/ tests/opcache-smoke-test.php refused
 *     php -d opcache.enable_cli=1 -d opcache.restrict_api="$PWD/tests/" tests/opcache-smoke-test.php allowed
 *     cd tests && php -d opcache.enable_cli=1 -d opcache.restrict_api="$PWD/" opcache-smoke-test.php allowed
 *
 * Exits non-zero when either disagrees with the expected outcome, or when
 * OPcache is not loaded.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script; not shipped (see .distignore).

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

$want = $argv[1] ?? '';
if ( 'allowed' !== $want && 'refused' !== $want ) {
	echo "usage: php -d opcache.enable_cli=1 -d opcache.restrict_api=... tests/opcache-smoke-test.php allowed|refused\n";
	exit( 2 );
}

if ( ! function_exists( 'opcache_invalidate' ) ) {
	echo "FAIL - OPcache is not loaded, so nothing was tested\n";
	exit( 1 );
}

$source = file_get_contents( __DIR__ . '/../checkview.php' );
if ( ! preg_match( '/function checkview_opcache_api_allowed\(.*?\n}\n/s', $source, $m ) ) {
	echo "FAIL - checkview_opcache_api_allowed() not found in checkview.php\n";
	exit( 1 );
}
eval( $m[0] );

// The helper's input, prepared as checkview_invalidate_opcache() does under the CLI.
$script = (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' );
if ( '' !== $script ) {
	$real   = realpath( $script );
	$script = false !== $real ? $real : $script;
}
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
$result = opcache_invalidate( __FILE__, true );
restore_error_handler();

// A refused call warns and returns false: either one counts.
$php_says  = ( $warned || false === $result ) ? 'refused' : 'allowed';
$rule_says = $expected ? 'allowed' : 'refused';
$label     = sprintf( 'restrict_api "%s", script "%s": expected %s, PHP %s, rule %s', $restrict, $script, $want, $php_says, $rule_says );
if ( $want === $php_says && $want === $rule_says ) {
	echo "ok   - $label\n";
	exit( 0 );
}
echo "FAIL - $label\n";
exit( 1 );

<?php
/**
 * Tests the log of hosts the site's server calls during a CheckView test:
 * it must record host names and counts only, and must never change a call.
 *
 * Self-contained: WordPress is stubbed below, so this runs with plain PHP
 * (8.0+) from the plugin root:
 *
 *     php tests/outbound-watch-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with WordPress stubs; not shipped (see .distignore).

// Command line only: if a copy of this file reaches a site, a web request must not run it.
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'CHECKVIEW_INC_DIR', dirname( __DIR__ ) . '/includes/' );

const TEST_UUID = '1b4e28ba-2fa1-4d3b-8c5e-6a1f0b3c9d2e';

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/* ---- WordPress stubs ---------------------------------------------------- */

$GLOBALS['cv_t_hooks'] = array();
function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['cv_t_hooks'][ $hook ][] = array( $cb, $accepted_args );
	return true;
}
function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['cv_t_hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}
function wp_parse_url( $url, $component = -1 ) {
	if ( ! empty( $GLOBALS['cv_t_parse_throws'] ) ) {
		throw new Error( 'parse failed' );
	}
	return parse_url( $url, $component );
}
function home_url() {
	return 'https://Shop.Example.com/store';
}
$GLOBALS['cv_t_ajax'] = false;
function wp_doing_ajax() {
	return $GLOBALS['cv_t_ajax'];
}
$GLOBALS['cv_t_test_id'] = TEST_UUID;
function checkview_get_test_id() {
	return $GLOBALS['cv_t_test_id'];
}
class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $type . ' | ' . $line;
	}
}

/* ---- Code under test ---------------------------------------------------- */

require CHECKVIEW_INC_DIR . 'class-checkview-outbound-watch.php';

/* ---- Helpers ------------------------------------------------------------ */

$cv_t_failures = 0;
$cv_t_count    = 0;
function cv_t_check( $label, $ok ) {
	global $cv_t_failures, $cv_t_count;
	++$cv_t_count;
	if ( $ok ) {
		echo "ok   $label\n";
	} else {
		++$cv_t_failures;
		echo "FAIL $label\n";
	}
}
/** A new signed test request. */
function cv_t_request() {
	$GLOBALS['cv_t_hooks']        = array();
	$GLOBALS['cv_t_parse_throws'] = false;
	$GLOBALS['cv_t_ajax']         = false;
	Checkview_Admin_Logs::$lines  = array();
	$watch                        = new Checkview_Outbound_Watch();
	$watch->register();
	return $watch;
}
/** The HTTP API reporting a call it made, as core fires it. */
function cv_t_call( $url ) {
	$args = array(
		'headers' => array( 'Authorization' => 'Bearer SECRET-TOKEN-123' ),
		'body'    => 'email=shopper@example.com&key=SECRET-BODY-456',
	);
	do_action( 'http_api_debug', array( 'response' => array( 'code' => 200 ) ), 'response', 'WpOrg\Requests\Requests', $args, $url );
}
function cv_t_line() {
	return Checkview_Admin_Logs::$lines[0] ?? '';
}

/* ---- Tests -------------------------------------------------------------- */

echo "\nWhat is recorded\n";

cv_t_request();
do_action( 'shutdown' );
cv_t_check( 'a request that calls nothing writes no line', array() === Checkview_Admin_Logs::$lines );

cv_t_request();
cv_t_call( 'https://graph.facebook.com/v23.0/1234567890123/events?access_token=SECRET-QUERY-789' );
cv_t_call( 'https://GRAPH.facebook.com./v23.0/1234567890123/events' );
cv_t_call( 'https://api.stripe.com:443/v1/payment_intents/pi_SECRETID' );
cv_t_call( 'https://user:SECRET-PASS@hooks.example.net/catch/999/abc' );
cv_t_call( 'https://shop.example.com/wp-admin/admin-post.php?action=wp_async_task' );
cv_t_call( 'http://203.0.113.7/collect' );
cv_t_call( 'http://[2001:db8::1]:8080/collect' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'one line is written, to the outbound log', 1 === count( Checkview_Admin_Logs::$lines ) && 0 === strpos( $line, 'outbound-logs | ' ) );
cv_t_check( 'it names the test and the kind of request', false !== strpos( $line, 'Server calls during test [' . TEST_UUID . '], page request: ' ) );
cv_t_check( 'hosts are counted, whatever their case, trailing dot or port', false !== strpos( $line, 'graph.facebook.com x2' ) && false !== strpos( $line, 'api.stripe.com x1' ) );
cv_t_check( 'a call to the site itself is marked', false !== strpos( $line, 'shop.example.com (this site) x1' ) );
cv_t_check( 'IP addresses are recorded as hosts', false !== strpos( $line, '203.0.113.7 x1' ) && false !== strpos( $line, '[2001:db8::1] x1' ) );
cv_t_check( 'a URL with a user and password keeps only the host', false !== strpos( $line, 'hooks.example.net x1' ) );
$leaks = array( 'SECRET', '1234567890123', 'pi_', 'access_token', '/v23.0', 'admin-post', 'wp_async', 'shopper@', 'user:', '/catch', '?', '8080', ':443' );
$found = array_filter(
	$leaks,
	function ( $needle ) use ( $line ) {
		return false !== strpos( $line, $needle );
	}
);
cv_t_check( 'no path, query, id, port, credential, header or body reaches the log', array() === $found );

cv_t_request();
$GLOBALS['cv_t_ajax'] = true;
cv_t_call( 'https://a.klaviyo.com/client/events/' );
do_action( 'shutdown' );
cv_t_check( 'an AJAX request is labelled as one', false !== strpos( cv_t_line(), 'AJAX request: a.klaviyo.com x1.' ) );

cv_t_request();
$GLOBALS['cv_t_test_id'] = false;
cv_t_call( 'https://api.example.org/' );
do_action( 'shutdown' );
cv_t_check( 'a request with no readable test id still writes its calls', false !== strpos( cv_t_line(), 'during test [unknown]' ) );
$GLOBALS['cv_t_test_id'] = TEST_UUID;

echo "\nOdd input\n";

cv_t_request();
cv_t_call( '/relative/path?x=1' );
cv_t_call( 'https://exa mple.com/?q=SECRET' );
cv_t_call( "https://evil.example\r\nForged: line/" );
cv_t_call( 'https://' . str_repeat( 'a', 200 ) . '.example/' );
do_action( 'http_api_debug', null, 'response', 'x', array(), array( 'not', 'a', 'string' ) );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'addresses without a usable host are counted, not written', false !== strpos( $line, 'unreadable address x5' ) && false === strpos( $line, 'SECRET' ) && false === strpos( $line, 'Forged' ) && false === strpos( $line, 'aaaaaaaa' ) );

cv_t_request();
for ( $i = 1; $i <= Checkview_Outbound_Watch::MAX_HOSTS + 5; $i++ ) {
	cv_t_call( 'https://host' . $i . '.example/' );
}
cv_t_call( 'https://host1.example/' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'at most ' . Checkview_Outbound_Watch::MAX_HOSTS . ' hosts are named, the rest are counted', Checkview_Outbound_Watch::MAX_HOSTS === substr_count( $line, '.example x' ) && false !== strpos( $line, 'other hosts x5' ) && false !== strpos( $line, 'host1.example x2' ) );

cv_t_request();
$GLOBALS['cv_t_parse_throws'] = true;
$threw                        = false;
try {
	cv_t_call( 'https://api.example.org/' );
	do_action( 'shutdown' );
} catch ( Throwable $e ) {
	$threw = true;
}
cv_t_check( 'a failure while watching never reaches the request', false === $threw );

echo "\nSwitching it off\n";

$GLOBALS['cv_t_options']['cv_outbound_watch'] = 'off';
cv_t_request();
cv_t_check( 'cv_outbound_watch = off: nothing is hooked', array() === $GLOBALS['cv_t_hooks'] );
cv_t_call( 'https://api.example.org/' );
do_action( 'shutdown' );
cv_t_check( 'and nothing is written', array() === Checkview_Admin_Logs::$lines );
unset( $GLOBALS['cv_t_options']['cv_outbound_watch'] );

cv_t_request();
$registered = $GLOBALS['cv_t_hooks'];
cv_t_check( 'it listens on http_api_debug and shutdown only (an action cannot change a call)', array( 'http_api_debug', 'shutdown' ) === array_keys( $registered ) );

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";

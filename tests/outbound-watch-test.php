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
 * Not covered here: that the class is only built for a signed CheckView
 * request (wiring in class-checkview.php), and how the real wp_parse_url()
 * treats a scheme-less `//host/path` URL (the stub is plain parse_url()).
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
function site_url() {
	return 'https://wp.example.com/core';
}
$GLOBALS['cv_t_filters'] = array();
function apply_filters( $hook, $value, ...$args ) {
	return array_key_exists( $hook, $GLOBALS['cv_t_filters'] ) ? $GLOBALS['cv_t_filters'][ $hook ] : $value;
}
class WP_Error {
	private $code;
	public function __construct( $code ) {
		$this->code = $code;
	}
	public function get_error_code() {
		return $this->code;
	}
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
/** The helper's real UUID check writes to another log when the value is not one. The watcher must not use it. */
function checkview_is_valid_uuid( $uuid ) {
	Checkview_Admin_Logs::add( 'ip-logs', 'Invalid UUID [' . $uuid . '].' );
	return false;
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
	$GLOBALS['cv_t_filters']      = array();
	$GLOBALS['cv_t_parse_throws'] = false;
	$GLOBALS['cv_t_ajax']         = false;
	Checkview_Admin_Logs::$lines  = array();
	$watch                        = new Checkview_Outbound_Watch();
	$watch->register();
	return $watch;
}
/** The HTTP API reporting a call, as core fires it. */
function cv_t_call( $url, $method = 'POST', $response = null ) {
	$args = array(
		'method'  => $method,
		'headers' => array( 'Authorization' => 'Bearer SECRET-TOKEN-123' ),
		'body'    => 'email=shopper@example.com&key=SECRET-BODY-456',
	);
	do_action( 'http_api_debug', null === $response ? array( 'response' => array( 'code' => 200 ) ) : $response, 'response', 'WpOrg\Requests\Requests', $args, $url );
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
cv_t_call( 'https://graph.facebook.com/v23.0/me', 'get' );
cv_t_call( 'https://api.stripe.com:443/v1/payment_intents/pi_SECRETID' );
cv_t_call( 'https://user:SECRET-PASS@hooks.example.net/catch/999/abc' );
cv_t_call( 'https://shop.example.com/wp-admin/admin-post.php?action=wp_async_task' );
cv_t_call( 'https://wp.example.com/wp-cron.php?doing_wp_cron=1', 'GET' );
cv_t_call( 'http://8.8.8.8/collect' );
cv_t_call( 'http://[2606:4700::1111]:8080/collect' );
cv_t_call( 'https://api.example.org/odd', 'PROPFIND' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'one line is written, to the outbound log', 1 === count( Checkview_Admin_Logs::$lines ) && 0 === strpos( $line, 'outbound-logs | ' ) );
cv_t_check( 'it names the test and the kind of request', false !== strpos( $line, 'Server calls during test [' . TEST_UUID . '], page request: ' ) );
cv_t_check( 'calls are counted by host and method, whatever the case, trailing dot or port', false !== strpos( $line, 'graph.facebook.com POST x2' ) && false !== strpos( $line, 'graph.facebook.com GET x1' ) && false !== strpos( $line, 'api.stripe.com POST x1' ) );
cv_t_check( 'calls to the site itself are marked (home and site address)', false !== strpos( $line, 'shop.example.com (this site) POST x1' ) && false !== strpos( $line, 'wp.example.com (this site) GET x1' ) );
cv_t_check( 'public IP addresses are recorded as hosts', false !== strpos( $line, '8.8.8.8 POST x1' ) && false !== strpos( $line, '[2606:4700::1111] POST x1' ) && false === strpos( $line, 'private address' ) );
cv_t_check( 'a URL with a user and password keeps only the host', false !== strpos( $line, 'hooks.example.net POST x1' ) );
cv_t_check( 'an unusual method is written as OTHER', false !== strpos( $line, 'api.example.org OTHER x1' ) && false === strpos( $line, 'PROPFIND' ) );
$leaks = array( 'SECRET', '1234567890123', 'pi_', 'access_token', '/v23.0', 'admin-post', 'wp_async', 'wp-cron', 'shopper@', 'user:', '/catch', '?', '8080', ':443' );
$found = array_filter(
	$leaks,
	function ( $needle ) use ( $line ) {
		return false !== strpos( $line, $needle );
	}
);
cv_t_check( 'no path, query, id, port, credential, header or body reaches the log', array() === $found );
do_action( 'shutdown' );
cv_t_check( 'the line is written once', 1 === count( Checkview_Admin_Logs::$lines ) );

cv_t_request();
$GLOBALS['cv_t_ajax'] = true;
cv_t_call( 'https://a.klaviyo.com/client/events/' );
do_action( 'shutdown' );
cv_t_check( 'an AJAX request is labelled as one', false !== strpos( cv_t_line(), 'AJAX request: a.klaviyo.com POST x1.' ) );

foreach ( array( false, 'not-a-uuid', str_repeat( 'x', 500 ) ) as $bad_id ) {
	cv_t_request();
	$GLOBALS['cv_t_test_id'] = $bad_id;
	cv_t_call( 'https://api.example.org/' );
	do_action( 'shutdown' );
	$this_ok = false !== strpos( cv_t_line(), 'during test [unknown]' ) && 1 === count( Checkview_Admin_Logs::$lines ) && 0 === strpos( cv_t_line(), 'outbound-logs | ' );
	$ok      = isset( $ok ) ? ( $ok && $this_ok ) : $this_ok;
}
cv_t_check( 'a missing or malformed test id is written as unknown, and nothing is written to any other log', $ok );
$GLOBALS['cv_t_test_id'] = TEST_UUID;

echo "\nCalls that were not sent, or failed\n";

cv_t_request();
cv_t_call( 'https://api.avalara.com/v2/transactions', 'POST', new WP_Error( 'http_request_not_executed' ) );
cv_t_call( 'https://api.example.org/slow', 'POST', new WP_Error( 'http_request_failed' ) );
cv_t_call( 'https://api.example.org/slow', 'POST' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'a call the site refused to send is marked "not sent"', false !== strpos( $line, 'api.avalara.com POST (not sent) x1' ) );
cv_t_check( 'a call that failed is marked "failed", apart from the ones that went through', false !== strpos( $line, 'api.example.org POST (failed) x1' ) && false !== strpos( $line, 'api.example.org POST x1' ) );

echo "\nHosts that say too much\n";

cv_t_request();
cv_t_call( 'https://eoabc123xyz9k2.m.pipedream.net/' );
cv_t_call( 'https://0123456789abcdef0123.ngrok-free.app/hook' );
cv_t_call( 'https://12345678.fls.doubleclick.net/activity' );
cv_t_call( 'https://api.stripe.com/v1/charges' );
cv_t_call( 'https://checkout-gateway.example.com/pay' );
cv_t_call( 'https://abc123def456ghi7.com/' );
cv_t_call( 'http://10.0.3.12/internal' );
cv_t_call( 'http://127.0.0.1:9200/_search' );
cv_t_call( 'http://[::1]/x' );
cv_t_call( 'http://[::ffff:10.0.3.12]/x' );
cv_t_call( 'http://[fd00::10.0.0.5]/x' );
cv_t_call( 'https://abcdefghijklmnopqrst.supabase.co/rest' );
cv_t_call( 'http://api_gateway.internal/x' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'a first label that looks like a token is written as *', false !== strpos( $line, '*.m.pipedream.net POST x1' ) && false !== strpos( $line, '*.ngrok-free.app POST x1' ) && false !== strpos( $line, '*.fls.doubleclick.net POST x1' ) && false !== strpos( $line, '*.supabase.co POST x1' ) && false === strpos( $line, 'eoabc123' ) && false === strpos( $line, '0123456789abcdef' ) );
cv_t_check( 'ordinary host names are written in full', false !== strpos( $line, 'api.stripe.com POST x1' ) && false !== strpos( $line, 'checkout-gateway.example.com POST x1' ) && false !== strpos( $line, 'abc123def456ghi7.com POST x1' ) && false !== strpos( $line, 'api_gateway.internal POST x1' ) );
cv_t_check( 'private and loopback addresses are written as "private address"', false !== strpos( $line, 'private address POST x5' ) && false === strpos( $line, 'fd00' ) && false === strpos( $line, '10.0.3.12' ) && false === strpos( $line, '127.0.0.1' ) && false === strpos( $line, 'ffff' ) );

echo "\nOdd input\n";

cv_t_request();
cv_t_call( '/relative/path?x=1' );
cv_t_call( 'https://exa mple.com/?q=SECRET' );
cv_t_call( "https://evil.example\r\nForged: line/" );
cv_t_call( 'https://' . str_repeat( 'a', 200 ) . '.example/' );
cv_t_call( 'https://b%C3%BCcher.example/' );
do_action( 'http_api_debug', null, 'response', 'x', array(), array( 'not', 'a', 'string' ) );
do_action( 'http_api_debug', null, 'response', 'x', 'not-an-array', 'https://api.example.org/' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'addresses without a usable host are counted, not written', false !== strpos( $line, 'unreadable address x6' ) && false === strpos( $line, 'SECRET' ) && false === strpos( $line, 'Forged' ) && false === strpos( $line, 'aaaaaaaa' ) );
cv_t_check( 'request arguments that are not an array do not matter', false !== strpos( $line, 'api.example.org GET x1' ) );

cv_t_request();
for ( $i = 1; $i <= Checkview_Outbound_Watch::MAX_ENTRIES + 5; $i++ ) {
	cv_t_call( 'https://host' . $i . '.example/' );
}
cv_t_call( 'https://host1.example/' );
do_action( 'shutdown' );
$line = cv_t_line();
cv_t_check( 'at most ' . Checkview_Outbound_Watch::MAX_ENTRIES . ' entries are named, the rest are counted', Checkview_Outbound_Watch::MAX_ENTRIES === substr_count( $line, '.example POST x' ) && false !== strpos( $line, 'other calls x5' ) && false !== strpos( $line, 'host1.example POST x2' ) );

cv_t_request();
for ( $i = 1; $i <= Checkview_Outbound_Watch::MAX_ENTRIES; $i++ ) {
	cv_t_call( 'https://' . str_pad( 'h' . $i, Checkview_Outbound_Watch::MAX_HOST_LENGTH - 8, 'x' ) . '.example/', 'OPTIONS', new WP_Error( 'http_request_not_executed' ) );
}
do_action( 'shutdown' );
cv_t_check( 'the longest possible line stays under the 4096 bytes the log reader takes', strlen( cv_t_line() ) < 4000 && Checkview_Outbound_Watch::MAX_ENTRIES === substr_count( cv_t_line(), '(not sent)' ) );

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

foreach ( array( 'off', 'OFF', 'no', 'false', '0' ) as $value ) {
	$GLOBALS['cv_t_options']['cv_outbound_watch'] = $value;
	cv_t_request();
	$off = isset( $off ) ? ( $off && array() === $GLOBALS['cv_t_hooks'] ) : array() === $GLOBALS['cv_t_hooks'];
}
cv_t_check( 'cv_outbound_watch = off (or no, false, 0): nothing is hooked', $off );
cv_t_call( 'https://api.example.org/' );
do_action( 'shutdown' );
cv_t_check( 'and nothing is written', array() === Checkview_Admin_Logs::$lines );
unset( $GLOBALS['cv_t_options']['cv_outbound_watch'] );

$GLOBALS['cv_t_hooks']                                     = array();
$GLOBALS['cv_t_filters']['checkview_outbound_watch_enabled'] = false;
( new Checkview_Outbound_Watch() )->register();
cv_t_check( 'the checkview_outbound_watch_enabled filter turns it off', array() === $GLOBALS['cv_t_hooks'] );
$GLOBALS['cv_t_filters'] = array( 'checkview_logging_enabled' => false );
( new Checkview_Outbound_Watch() )->register();
cv_t_check( 'a site that silences CheckView logs is not watched', array() === $GLOBALS['cv_t_hooks'] );

cv_t_request();
cv_t_check( 'it listens on http_api_debug and shutdown only (an action cannot change a call)', array( 'http_api_debug', 'shutdown' ) === array_keys( $GLOBALS['cv_t_hooks'] ) );

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";

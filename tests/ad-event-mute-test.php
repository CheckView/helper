<?php
/**
 * Tests that the requests of a CheckView test running with Disable Actions
 * on switch off the server-side ad events of Facebook for WooCommerce,
 * PixelYourSite and Pinterest for WooCommerce, and that every other request
 * leaves those plugins as they are.
 *
 * Self-contained: WordPress is stubbed below, so this runs with plain PHP
 * (8.0+) from the plugin root:
 *
 *     php tests/ad-event-mute-test.php
 *     CV_T_OLD_FACEBOOK=1 php tests/ad-event-mute-test.php
 *
 * The second form is a store on Facebook for WooCommerce older than 3.3.0
 * (a class constant cannot change, so it is a separate run).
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

const TEST_UUID  = '1b4e28ba-2fa1-4d3b-8c5e-6a1f0b3c9d2e';
const OTHER_UUID = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/* ---- WordPress stubs ---------------------------------------------------- */

$GLOBALS['cv_t_hooks']   = array();
$GLOBALS['cv_t_current'] = array();
function add_filter( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['cv_t_hooks'][ $hook ][ $priority ][] = array( $cb, $accepted_args );
	ksort( $GLOBALS['cv_t_hooks'][ $hook ], SORT_NUMERIC );
	return true;
}
function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $hook, $cb, $priority, $accepted_args );
}
/** Looks the callbacks up when it reaches each priority, as WP_Hook does. */
function cv_t_run( $hook, array $args, $is_filter ) {
	$GLOBALS['cv_t_current'][] = $hook;
	$last                      = null;
	while ( true ) {
		$next = null;
		foreach ( array_keys( $GLOBALS['cv_t_hooks'][ $hook ] ?? array() ) as $priority ) {
			if ( ( null === $last || $priority > $last ) && ( null === $next || $priority < $next ) ) {
				$next = $priority;
			}
		}
		if ( null === $next ) {
			break;
		}
		$last = $next;
		foreach ( $GLOBALS['cv_t_hooks'][ $hook ][ $next ] as $entry ) {
			$result = call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
			if ( $is_filter ) {
				$args[0] = $result;
			}
		}
	}
	array_pop( $GLOBALS['cv_t_current'] );
	return $is_filter ? $args[0] : null;
}
function apply_filters( $hook, $value, ...$args ) {
	return cv_t_run( $hook, array_merge( array( $value ), $args ), true );
}
function do_action( $hook, ...$args ) {
	cv_t_run( $hook, $args, false );
}
function remove_all_actions( $hook ) {
	unset( $GLOBALS['cv_t_hooks'][ $hook ] );
	return true;
}
function current_filter() {
	return end( $GLOBALS['cv_t_current'] );
}

$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}
$GLOBALS['cv_t_transients']       = array();
$GLOBALS['cv_t_transient_writes'] = 0;
function get_transient( $name ) {
	return $GLOBALS['cv_t_transients'][ $name ] ?? false;
}
function set_transient( $name, $value, $ttl = 0 ) {
	++$GLOBALS['cv_t_transient_writes'];
	$GLOBALS['cv_t_transients'][ $name ] = $value;
	return true;
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function wp_unslash( $value ) {
	return $value;
}

class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}

/** The helper's own lookups (checkview-functions.php), reduced to what they answer. */
$GLOBALS['cv_t_test_id']       = false;
$GLOBALS['cv_t_lookup_throws'] = false;
function checkview_get_test_id() {
	if ( $GLOBALS['cv_t_lookup_throws'] ) {
		throw new Error( 'lookup failed' );
	}
	return $GLOBALS['cv_t_test_id'];
}
function checkview_test_suppression_requested( $test_id ) {
	return get_option( 'disable_webhooks_' . $test_id ) === 'true' || get_option( 'disable_actions_' . $test_id ) === 'true';
}

/** Facebook for WooCommerce, as far as its version goes. */
if ( getenv( 'CV_T_OLD_FACEBOOK' ) ) {
	class WC_Facebookcommerce {
		const VERSION = '3.2.10';
	}
} else {
	class WC_Facebookcommerce {
		const VERSION = '3.7.9';
	}
}

/* ---- Code under test ---------------------------------------------------- */

require CHECKVIEW_INC_DIR . 'class-checkview-ad-event-mute.php';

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
/** A new request: fresh hooks, fresh object, as the helper builds it for a signed request. */
function cv_t_request( $test_id, array $query = array() ) {
	$GLOBALS['cv_t_hooks']         = array();
	$GLOBALS['cv_t_current']       = array();
	$GLOBALS['cv_t_test_id']       = $test_id;
	$GLOBALS['cv_t_lookup_throws'] = false;
	$_REQUEST                      = $query;
	Checkview_Admin_Logs::$lines   = array();
	$mute                          = new Checkview_Ad_Event_Mute();
	$mute->register();
	return $mute;
}
function cv_t_test_started( $test_id ) {
	$GLOBALS['cv_t_options'][ 'disable_webhooks_' . $test_id ] = 'true';
	$GLOBALS['cv_t_options'][ 'disable_actions_' . $test_id ]  = 'true';
}
function cv_t_test_completed( $test_id ) {
	unset( $GLOBALS['cv_t_options'][ 'disable_webhooks_' . $test_id ], $GLOBALS['cv_t_options'][ 'disable_actions_' . $test_id ] );
}
/** What each plugin would decide in this request. */
function cv_t_answers() {
	return array(
		'facebook_crawler'   => apply_filters( 'wc_facebook_is_crawler_request', false, 'Mozilla/5.0' ),
		'pys_skip'           => apply_filters( 'pys_rest_skip_bot_events', false, null ),
		'pys_disable_send'   => apply_filters( 'pys_disable_server_event_filter', false ),
		'pinterest_tracking' => apply_filters( 'woocommerce_pinterest_disable_tracking', false ),
		'pinterest_capi'     => apply_filters( 'woocommerce_pinterest_disable_conversions_api_user_consent', false ),
	);
}
function cv_t_all( array $answers, $expected ) {
	foreach ( $answers as $answer ) {
		if ( $answer !== $expected ) {
			return false;
		}
	}
	return true;
}
function cv_t_logged( $needle ) {
	foreach ( Checkview_Admin_Logs::$lines as $line ) {
		if ( false !== strpos( $line, $needle ) ) {
			return true;
		}
	}
	return false;
}

$old_facebook = (bool) getenv( 'CV_T_OLD_FACEBOOK' );

/* ---- Requests that must not be touched ---------------------------------- */

echo "\nRequests that are left alone\n";

cv_t_request( false );
cv_t_check( 'no test id: every plugin keeps its own answer', cv_t_all( cv_t_answers(), false ) );
do_action( 'shutdown' );
cv_t_check( 'nothing is stored or logged', 0 === $GLOBALS['cv_t_transient_writes'] && array() === Checkview_Admin_Logs::$lines );

cv_t_request( OTHER_UUID );
cv_t_check( 'a test with Disable Actions off: every plugin keeps its own answer', cv_t_all( cv_t_answers(), false ) );
cv_t_check( 'and nothing is stored', 0 === $GLOBALS['cv_t_transient_writes'] );

/* ---- A test with Disable Actions on ------------------------------------- */

echo "\nA test with Disable Actions on\n";

// First request of the test: the options are not written yet, the page URL carries the setting.
cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
cv_t_check( 'first request (setting only in the URL): all switches are on', cv_t_all( cv_t_answers(), true ) );
cv_t_check( 'the marker for later requests is written once', 1 === $GLOBALS['cv_t_transient_writes'] && 1 === get_transient( 'checkview_mute_ad_events_' . TEST_UUID ) );
do_action( 'shutdown' );
cv_t_check( 'one log line names the three plugins and the test', 1 === count( Checkview_Admin_Logs::$lines ) && cv_t_logged( 'Facebook for WooCommerce, PixelYourSite, Pinterest for WooCommerce for test [' . TEST_UUID . ']' ) );

// A later request of the test: options set, nothing in the URL.
cv_t_test_started( TEST_UUID );
unset( $GLOBALS['cv_t_transients'][ 'checkview_mute_ad_events_' . TEST_UUID ] );
$mute = cv_t_request( TEST_UUID );
cv_t_check( 'later request (options set): all switches are on', cv_t_all( cv_t_answers(), true ) );

// The test completes at shutdown, while plugins still send.
cv_t_test_completed( TEST_UUID );
cv_t_check( 'the same request after the test completed: still on', cv_t_all( cv_t_answers(), true ) );

// A request after completion: options gone, nothing in the URL, marker left by the earlier requests.
cv_t_request( TEST_UUID );
cv_t_check( 'a request after the test completed (marker only): all switches are on', cv_t_all( cv_t_answers(), true ) );

cv_t_request( OTHER_UUID );
cv_t_check( 'another test is not affected by that marker', cv_t_all( cv_t_answers(), false ) );

cv_t_request( TEST_UUID, array( 'disable_actions' => 'false' ) );
unset( $GLOBALS['cv_t_transients'][ 'checkview_mute_ad_events_' . TEST_UUID ] );
cv_t_check( 'disable_actions=false in the URL does not turn anything on', cv_t_all( cv_t_answers(), false ) );

cv_t_test_started( TEST_UUID );
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
cv_t_check( 'the kill switch leaves every plugin alone', cv_t_all( cv_t_answers(), false ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

cv_t_request( TEST_UUID );
$GLOBALS['cv_t_lookup_throws'] = true;
cv_t_check( 'a failing lookup leaves every plugin alone (no error escapes)', cv_t_all( cv_t_answers(), false ) );

cv_t_request( TEST_UUID );
cv_t_check(
	'an answer a plugin or consent tool already gave is kept',
	true === apply_filters( 'wc_facebook_is_crawler_request', true, 'crawler' ) && true === apply_filters( 'woocommerce_pinterest_disable_tracking', true )
);

/* ---- Facebook for WooCommerce before 3.3.0 ------------------------------ */

echo "\nFacebook for WooCommerce tracker switch (versions before 3.3.0 only)\n";

cv_t_request( TEST_UUID );
$enabled = apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', true );
if ( $old_facebook ) {
	cv_t_check( '3.2.10, held test request: the tracker is switched off', false === $enabled );
	cv_t_request( OTHER_UUID );
	cv_t_check( '3.2.10, any other request: the tracker stays on', true === apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', true ) );
} else {
	cv_t_check( '3.7.9, held test request: the tracker stays on (the crawler switch does the work)', true === $enabled );
}
cv_t_request( TEST_UUID );
cv_t_check( 'a store that switched the tracker off keeps it off', false === apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', false ) );

/* ---- PixelYourSite hand-over to its background request ------------------ */

echo "\nPixelYourSite hand-over (versions without the newer switch)\n";

$launched = array();
$launch   = function ( $events ) use ( &$launched ) {
	$launched[] = current_filter();
};

cv_t_request( TEST_UUID );
add_action( 'pys_send_server_event', $launch, 10, 1 );
add_action( 'pys_send_openai_server_event', $launch, 10, 1 );
do_action( 'pys_send_server_event', array( 'PageView' ) );
do_action( 'pys_send_openai_server_event', array( 'PageView' ) );
cv_t_check( 'held test request: nothing is handed to the background request', array() === $launched );
do_action( 'pys_send_server_event', array( 'AddToCart' ) );
cv_t_check( 'a second event in the same request is not handed over either', array() === $launched );
do_action( 'shutdown' );
cv_t_check( 'the log line names PixelYourSite', cv_t_logged( 'PixelYourSite for test [' . TEST_UUID . ']' ) );

cv_t_request( OTHER_UUID );
add_action( 'pys_send_server_event', $launch, 10, 1 );
do_action( 'pys_send_server_event', array( 'PageView' ) );
cv_t_check( 'any other request: the hand-over runs as usual', array( 'pys_send_server_event' ) === $launched );

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";

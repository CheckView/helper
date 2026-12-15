<?php
/**
 * Tests that the requests of a CheckView test running with Disable Actions
 * on switch off the server-side ad events of Facebook for WooCommerce,
 * PixelYourSite, Pinterest for WooCommerce, Meta Pixel for WordPress and
 * Stape, and that every other request leaves those plugins as they are.
 *
 * Self-contained: WordPress is stubbed below, so this runs with plain PHP
 * (8.0+) from the plugin root:
 *
 *     php tests/ad-event-mute-test.php
 *     CV_T_OLD_VERSIONS=1 php tests/ad-event-mute-test.php
 *     CV_T_NO_VERSIONS=1 php tests/ad-event-mute-test.php
 *     CV_T_NO_META=1 php tests/ad-event-mute-test.php
 *     CV_T_NO_HELPERS=1 php tests/ad-event-mute-test.php
 *
 * The second form is a store on Facebook for WooCommerce older than 3.3.0
 * and Pinterest for WooCommerce older than 1.6.3. The third is a store
 * whose plugin versions cannot be read. A constant cannot change, so each
 * is a separate run.
 *
 * The filters are called by hand here. Where each plugin asks them:
 *   - wc_facebook_is_crawler_request: facebook-for-woocommerce,
 *     facebook-commerce-events-tracker.php, is_crawler_request(), called
 *     first in send_api_event().
 *   - facebook_for_woocommerce_integration_pixel_enabled: same file,
 *     is_pixel_enabled(), asked in the constructor.
 *   - facebook_release_signals (AJAX): includes/Events/ReleaseSignalsAjax.php.
 *   - pys_rest_skip_bot_events: pixelyoursite, includes/class-pys.php,
 *     skip_server_events_for_bot().
 *   - pys_disable_server_event_filter: modules/facebook/facebook-server.php,
 *     sendEvent(). pys_send_server_event: same file, sendEventsAsync().
 *   - woocommerce_pinterest_disable_conversions_api_user_consent:
 *     pinterest-for-woocommerce, src/Tracking.php, track_event().
 *   - woocommerce_pinterest_disable_tracking: class-pinterest-for-woocommerce.php,
 *     init_tracking().
 *   - option_gtm_server_side_webhooks_container_url: gtm-server-side,
 *     includes/class-gtm-server-side-helpers.php, send_webhook_request().
 *   - woocommerce_new_order: its
 *     includes/class-gtm-server-side-api-data-manager-ingest.php, init().
 *
 * Not covered here: that the class is only built for a signed CheckView
 * request (wiring in class-checkview.php).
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
function remove_action( $hook, $cb, $priority = 10 ) {
	foreach ( $GLOBALS['cv_t_hooks'][ $hook ][ $priority ] ?? array() as $i => $entry ) {
		if ( $entry[0] === $cb ) {
			unset( $GLOBALS['cv_t_hooks'][ $hook ][ $priority ][ $i ] );
			return true;
		}
	}
	return false;
}
function current_filter() {
	return end( $GLOBALS['cv_t_current'] );
}

$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	if ( ! isset( $GLOBALS['cv_t_options'][ $name ] ) ) {
		return $default;
	}
	return apply_filters( 'option_' . $name, $GLOBALS['cv_t_options'][ $name ] );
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
/** wp_send_json_error() ends the request; here it throws so the test can go on. */
class CV_T_Request_Ended extends Exception {
	public $data;
	public $status;
	public function __construct( $data, $status ) {
		parent::__construct( 'request ended' );
		$this->data   = $data;
		$this->status = $status;
	}
}
function wp_send_json_error( $data = null, $status = null ) {
	throw new CV_T_Request_Ended( $data, $status );
}
function wp_send_json_success( $data = null, $status = null ) {
	throw new CV_T_Request_Ended( 'success', $status );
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
$GLOBALS['cv_t_lookups']       = 0;
// A run without them is a request where the helper's functions file did not load.
if ( ! getenv( 'CV_T_NO_HELPERS' ) ) {
	function checkview_get_test_id() {
		++$GLOBALS['cv_t_lookups'];
		if ( $GLOBALS['cv_t_lookup_throws'] ) {
			throw new Error( 'lookup failed' );
		}
		return $GLOBALS['cv_t_test_id'];
	}
	function checkview_test_suppression_requested( $test_id ) {
		return get_option( 'disable_webhooks_' . $test_id ) === 'true' || get_option( 'disable_actions_' . $test_id ) === 'true';
	}
}

/** Facebook for WooCommerce and Pinterest for WooCommerce, as far as their versions go. */
if ( getenv( 'CV_T_NO_VERSIONS' ) ) {
	// Neither plugin's version can be read.
	define( 'CV_T_NO_VERSIONS', true );
} elseif ( getenv( 'CV_T_OLD_VERSIONS' ) ) {
	// Only the loader constant exists, the last one the lookup tries.
	class WC_Facebook_Loader {
		const PLUGIN_VERSION = '3.2.10';
	}
	define( 'PINTEREST_FOR_WOOCOMMERCE_VERSION', '1.6.2' );
} else {
	class WC_Facebookcommerce {
		const VERSION = '3.7.9';
	}
	define( 'PINTEREST_FOR_WOOCOMMERCE_VERSION', '1.6.4' );
}

/** Meta Pixel for WordPress: its send class, unless this run is a store without it. */
if ( ! getenv( 'CV_T_NO_META' ) ) {
	class CV_T_Meta_Server_Side_Event {}
	class_alias( 'CV_T_Meta_Server_Side_Event', 'FacebookPixelPlugin\\Core\\FacebookServerSideEvent' );
}
$cv_t_meta = ! getenv( 'CV_T_NO_META' );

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
function cv_t_request( $test_id, array $query = array(), $lookup_throws = false ) {
	$GLOBALS['cv_t_hooks']         = array();
	$GLOBALS['cv_t_current']       = array();
	$GLOBALS['cv_t_test_id']       = $test_id;
	$GLOBALS['cv_t_lookup_throws'] = $lookup_throws;
	$GLOBALS['cv_t_lookups']       = 0;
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
		'pinterest_capi'     => apply_filters( 'woocommerce_pinterest_disable_conversions_api_user_consent', false ),
	) + ( $GLOBALS['cv_t_meta'] ? array( 'meta_pixel_held' => array() === apply_filters( 'before_conversions_api_event_sent', array( 'PageView' ) ) ) : array() );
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

$old_versions = (bool) getenv( 'CV_T_OLD_VERSIONS' );

/* ---- The helper's functions are not loaded ------------------------------ */

if ( getenv( 'CV_T_NO_HELPERS' ) ) {
	echo "\nHelper functions not loaded\n";
	cv_t_test_started( TEST_UUID );
	cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
	cv_t_check( 'nothing is held and nothing fails', cv_t_all( cv_t_answers(), false ) );
	cv_t_check( 'no marker is written', 0 === $GLOBALS['cv_t_transient_writes'] );
	$missing = array_filter( Checkview_Admin_Logs::$lines, function ( $l ) { return false !== strpos( $l, 'helper functions were not loaded' ); } );
	cv_t_check( 'it is said once in the log, however many plugins ask', 1 === count( $missing ) );
	echo "\n";
	$GLOBALS['cv_t_done'] = true;
	if ( $cv_t_failures ) {
		echo "$cv_t_failures of $cv_t_count checks FAILED\n";
		exit( 1 );
	}
	echo "All $cv_t_count checks passed\n";
	exit( 0 );
}

/* ---- Requests that must not be touched ---------------------------------- */

echo "\nRequests that are left alone\n";

cv_t_request( false );
cv_t_check( 'no test id: every plugin keeps its own answer', cv_t_all( cv_t_answers(), false ) );
$lookups = $GLOBALS['cv_t_lookups'];
cv_t_answers();
cv_t_answers();
cv_t_check( 'the request\'s test id is looked up once, however many times plugins ask', $lookups === $GLOBALS['cv_t_lookups'] && 1 === $lookups );
do_action( 'shutdown' );
cv_t_check( 'nothing is stored or logged', 0 === $GLOBALS['cv_t_transient_writes'] && array() === Checkview_Admin_Logs::$lines );

cv_t_request( OTHER_UUID );
$lookups = $GLOBALS['cv_t_lookups'];
cv_t_check( 'a test with Disable Actions off: every plugin keeps its own answer', cv_t_all( cv_t_answers(), false ) );
cv_t_check( 'and nothing is stored', 0 === $GLOBALS['cv_t_transient_writes'] );
cv_t_answers();
cv_t_check( 'a readable id that is not held is looked up once too', 1 === $lookups && $lookups === $GLOBALS['cv_t_lookups'] );

/* ---- A test with Disable Actions on ------------------------------------- */

echo "\nA test with Disable Actions on\n";

// First request of the test: the options are not written yet, the page URL carries the setting.
cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
cv_t_check( 'first request (setting only in the URL): all switches are on', cv_t_all( cv_t_answers(), true ) );
cv_t_check( 'the marker for later requests is written once', 1 === $GLOBALS['cv_t_transient_writes'] && 1 === get_transient( 'checkview_mute_ad_events_' . TEST_UUID ) );
do_action( 'shutdown' );
cv_t_check( 'one log line names the plugins and the test', 1 === count( Checkview_Admin_Logs::$lines ) && cv_t_logged( 'Facebook for WooCommerce, PixelYourSite, Pinterest for WooCommerce' . ( $cv_t_meta ? ', Meta Pixel for WordPress' : '' ) . ' for test [' . TEST_UUID . ']' ) );

// A store whose plugins send nothing before the thank-you page: the first
// request still leaves the marker, with no plugin asking at all.
unset( $GLOBALS['cv_t_transients'][ 'checkview_mute_ad_events_' . TEST_UUID ] );
cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
cv_t_check( 'first request where no plugin asks: the marker is written anyway', 1 === get_transient( 'checkview_mute_ad_events_' . TEST_UUID ) );
do_action( 'shutdown' );
cv_t_check( 'and nothing is logged as held', array() === Checkview_Admin_Logs::$lines );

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

$writes = $GLOBALS['cv_t_transient_writes'];
cv_t_request( OTHER_UUID );
cv_t_check( 'another test is not affected by that marker', cv_t_all( cv_t_answers(), false ) );
cv_t_check( 'and no marker is written for it', $writes === $GLOBALS['cv_t_transient_writes'] && false === get_transient( 'checkview_mute_ad_events_' . OTHER_UUID ) );

unset( $GLOBALS['cv_t_transients'][ 'checkview_mute_ad_events_' . TEST_UUID ] );
cv_t_request( TEST_UUID, array( 'disable_actions' => 'false' ) );
cv_t_check( 'disable_actions=false in the URL does not turn anything on', cv_t_all( cv_t_answers(), false ) );

cv_t_test_started( TEST_UUID );
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
$writes = $GLOBALS['cv_t_transient_writes'];
cv_t_request( TEST_UUID, array( 'disable_actions' => 'true' ) );
cv_t_check( 'the kill switch leaves every plugin alone', cv_t_all( cv_t_answers(), false ) );
cv_t_check( 'and writes no marker', $writes === $GLOBALS['cv_t_transient_writes'] );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

cv_t_request( TEST_UUID, array(), true );
cv_t_check( 'a failing lookup leaves every plugin alone (no error escapes)', cv_t_all( cv_t_answers(), false ) );

cv_t_request( TEST_UUID, array( 'disable_webhooks' => 'true' ) );
cv_t_check( 'disable_webhooks=true in the URL turns the switches on as well', cv_t_all( cv_t_answers(), true ) );

cv_t_request( OTHER_UUID );
cv_t_check(
	'an answer a plugin or consent tool already gave is kept, and is not logged as held',
	true === apply_filters( 'wc_facebook_is_crawler_request', true, 'crawler' )
		&& true === apply_filters( 'woocommerce_pinterest_disable_tracking', true )
		&& true === apply_filters( 'pys_rest_skip_bot_events', true, null )
		&& true === apply_filters( 'woocommerce_pinterest_disable_conversions_api_user_consent', true )
);
do_action( 'shutdown' );
cv_t_check( 'a request that held nothing writes no log line', array() === Checkview_Admin_Logs::$lines );

/* ---- Facebook for WooCommerce: events the browser kept back until consent */

echo "\nFacebook for WooCommerce, events released after consent\n";

$handled = array();
$handler = function () use ( &$handled ) {
	$handled[] = current_filter();
};

cv_t_request( TEST_UUID );
add_action( 'wp_ajax_nopriv_facebook_release_signals', $handler, 10, 0 );
$ended = null;
try {
	do_action( 'wp_ajax_nopriv_facebook_release_signals' );
} catch ( CV_T_Request_Ended $e ) {
	$ended = $e;
}
cv_t_check( 'held test request: answered "Signals are held." with 403, as the plugin does without consent', $ended && 403 === $ended->status && array( 'message' => 'Signals are held.' ) === $ended->data );
cv_t_check( 'the plugin handler that would send them never runs', array() === $handled );
cv_t_check( 'it is logged, although the request ends there', cv_t_logged( 'Facebook for WooCommerce for test [' . TEST_UUID . ']' ) );

cv_t_request( OTHER_UUID );
add_action( 'wp_ajax_facebook_release_signals', $handler, 10, 0 );
do_action( 'wp_ajax_facebook_release_signals' );
cv_t_check( 'any other request: the plugin handler runs as usual', array( 'wp_ajax_facebook_release_signals' ) === $handled );

/* ---- Facebook for WooCommerce before 3.3.0 ------------------------------ */

echo "\nFacebook for WooCommerce tracker switch (versions before 3.3.0 only)\n";

cv_t_request( TEST_UUID );
$enabled = apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', true );
if ( defined( 'CV_T_NO_VERSIONS' ) ) {
	cv_t_check( 'version unreadable, held test request: the tracker is left alone', true === $enabled );
	cv_t_check( 'the per-event switches are still on', cv_t_all( cv_t_answers(), true ) );
} elseif ( $old_versions ) {
	cv_t_check( '3.2.10, held test request: the tracker is switched off', false === $enabled );
	cv_t_request( OTHER_UUID );
	cv_t_check( '3.2.10, any other request: the tracker stays on', true === apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', true ) );
} else {
	cv_t_check( '3.7.9, held test request: the tracker stays on (the crawler switch does the work)', true === $enabled );
}
cv_t_request( TEST_UUID );
cv_t_check( 'a store that switched the tracker off keeps it off', false === apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', false ) );

/* ---- Pinterest for WooCommerce before 1.6.3 ----------------------------- */

echo "\nPinterest for WooCommerce tracking switch (versions before 1.6.3 only)\n";

cv_t_request( TEST_UUID );
$disabled = apply_filters( 'woocommerce_pinterest_disable_tracking', false );
if ( defined( 'CV_T_NO_VERSIONS' ) ) {
	cv_t_check( 'version unreadable, held test request: tracking is left alone', false === $disabled );
} elseif ( $old_versions ) {
	cv_t_check( '1.6.2, held test request: tracking is switched off', true === $disabled );
	cv_t_request( OTHER_UUID );
	cv_t_check( '1.6.2, any other request: tracking stays on', false === apply_filters( 'woocommerce_pinterest_disable_tracking', false ) );
} else {
	cv_t_check( '1.6.4, held test request: the tag stays (the per-event switch does the work)', false === $disabled );
}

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

// OpenAI events the browser posts for the server to send.
$handled = array();
cv_t_request( TEST_UUID );
add_action( 'wp_ajax_nopriv_pys_openai_api_event', $handler, 10, 0 );
$ended = null;
try {
	do_action( 'wp_ajax_nopriv_pys_openai_api_event' );
} catch ( CV_T_Request_Ended $e ) {
	$ended = $e;
}
cv_t_check( 'held test request: the OpenAI AJAX endpoint is answered with success and its handler never runs', $ended && 'success' === $ended->data && array() === $handled && cv_t_logged( 'PixelYourSite for test [' . TEST_UUID . ']' ) );
cv_t_request( OTHER_UUID );
add_action( 'wp_ajax_pys_openai_api_event', $handler, 10, 0 );
do_action( 'wp_ajax_pys_openai_api_event' );
cv_t_check( 'any other request: the OpenAI AJAX handler runs as usual', array( 'wp_ajax_pys_openai_api_event' ) === $handled );

/* ---- Meta Pixel for WordPress ------------------------------------------- */

echo "\nMeta Pixel for WordPress\n";

$events = array( 'Purchase', 'AddToCart' );

if ( ! $cv_t_meta ) {
	// A store without Meta Pixel for WordPress: its two hook names carry no
	// plugin prefix, so whatever else uses them is left alone, even in a held
	// test request.
	cv_t_request( TEST_UUID );
	cv_t_check( 'no Meta Pixel: a held test request leaves the unprefixed send filter alone', $events === apply_filters( 'before_conversions_api_event_sent', $events ) );
	$launched = array();
	add_action( 'send_server_events', $launch, 10, 1 );
	do_action( 'send_server_events', $events, 2 );
	cv_t_check( 'and the unprefixed hand-over action runs as usual', array( 'send_server_events' ) === $launched );
	do_action( 'shutdown' );
	cv_t_check( 'nothing is logged for Meta Pixel', ! cv_t_logged( 'Meta Pixel' ) );
} else {
	cv_t_request( TEST_UUID );
	cv_t_check( 'held test request: the send gets an empty list, so nothing is sent', array() === apply_filters( 'before_conversions_api_event_sent', $events ) );
	do_action( 'shutdown' );
	cv_t_check( 'the log line names Meta Pixel', cv_t_logged( 'Meta Pixel for WordPress for test [' . TEST_UUID . ']' ) );

	cv_t_request( OTHER_UUID );
	cv_t_check( 'any other request: the events are sent as they are', $events === apply_filters( 'before_conversions_api_event_sent', $events ) );

	cv_t_request( TEST_UUID );
	cv_t_check( 'an empty list stays empty and is not logged as held', array() === apply_filters( 'before_conversions_api_event_sent', array() ) );
	do_action( 'shutdown' );
	cv_t_check( 'no log line for it', array() === Checkview_Admin_Logs::$lines );

	// The page's own events, handed to the plugin's background request.
	$launched = array();
	cv_t_request( TEST_UUID );
	add_action( 'send_server_events', $launch, 10, 1 );
	do_action( 'send_server_events', $events, 2 );
	cv_t_check( 'held test request: nothing is handed to the background request', array() === $launched );
	do_action( 'send_server_events', array( 'PageView' ), 1 );
	cv_t_check( 'a second hand-over in the same request (the footer) is stopped too', array() === $launched );
	do_action( 'shutdown' );
	cv_t_check( 'it is logged', cv_t_logged( 'Meta Pixel for WordPress for test [' . TEST_UUID . ']' ) );

	cv_t_request( OTHER_UUID );
	add_action( 'send_server_events', $launch, 10, 1 );
	do_action( 'send_server_events', $events, 2 );
	cv_t_check( 'any other request: the hand-over runs as usual', array( 'send_server_events' ) === $launched );
}

/* ---- Stape -------------------------------------------------------------- */

echo "\nStape\n";

// Its send_webhook_request(): reads the address, sends only when there is one.
$url_option = 'gtm_server_side_webhooks_container_url';
$sent       = array();
$webhook    = function () use ( &$sent, $url_option ) {
	if ( ! empty( get_option( $url_option ) ) ) {
		$sent[] = 'webhook';
	}
};

// A store without Stape: the new order is left alone.
cv_t_request( TEST_UUID );
$others = 0;
add_action( 'woocommerce_new_order', function () use ( &$others ) { ++$others; }, 10, 0 );
do_action( 'woocommerce_new_order', 1 );
do_action( 'shutdown' );
cv_t_check( 'no Stape: other new order listeners run and nothing is logged', 1 === $others && array() === Checkview_Admin_Logs::$lines );

// Declared inside an `if` so the check above runs without the class.
if ( ! class_exists( 'GTM_Server_Side_API_Data_Manager_Ingest', false ) ) {
	/** Stape's customer match listener. Keeps the key it read first, as the plugin does. */
	class GTM_Server_Side_API_Data_Manager_Ingest {
		public static $sent = 0;
		public static $key  = '';
		private static $instance;
		public static function instance() {
			self::$instance = self::$instance ?? new self();
			return self::$instance;
		}
		public function woocommerce_new_order() {
			if ( '' !== self::$key ) {
				++self::$sent;
			}
		}
	}
}
/** The store's new order, with Stape's two listeners on it. */
$new_order = function ( $test_id ) use ( $webhook, &$sent ) {
	$sent = array();
	GTM_Server_Side_API_Data_Manager_Ingest::$sent = 0;
	cv_t_request( $test_id );
	add_action( 'woocommerce_new_order', $webhook, 10, 0 );
	add_action( 'woocommerce_new_order', array( GTM_Server_Side_API_Data_Manager_Ingest::instance(), 'woocommerce_new_order' ), 10, 2 );
	do_action( 'woocommerce_new_order', 1, 'order' );
	do_action( 'shutdown' );
};

// Stape active, neither feature set up: nothing to hold, nothing to log.
$new_order( TEST_UUID );
cv_t_check( 'Stape not set up to send: nothing is logged as held', array() === $sent && array() === Checkview_Admin_Logs::$lines );

$GLOBALS['cv_t_options'][ $url_option ] = 'https://sgtm.example.test/webhook';
$new_order( TEST_UUID );
cv_t_check( 'held test request: no order webhook', array() === $sent );
cv_t_check( 'it is logged', cv_t_logged( 'Stape for test [' . TEST_UUID . ']' ) );
$new_order( OTHER_UUID );
cv_t_check( 'any other request: the webhook is sent', array( 'webhook' ) === $sent && array() === Checkview_Admin_Logs::$lines );

unset( $GLOBALS['cv_t_options'][ $url_option ] );
$GLOBALS['cv_t_options']['gtm_server_side_field_cust_match_container_api_key'] = 'key';
GTM_Server_Side_API_Data_Manager_Ingest::$key = 'key';
$new_order( TEST_UUID );
cv_t_check( 'held test request: the customer is not sent to customer match, with the key already read', 0 === GTM_Server_Side_API_Data_Manager_Ingest::$sent );
cv_t_check( 'it is logged too', cv_t_logged( 'Stape for test [' . TEST_UUID . ']' ) );
$new_order( OTHER_UUID );
cv_t_check( 'any other request: the customer is sent', 1 === GTM_Server_Side_API_Data_Manager_Ingest::$sent );
unset( $GLOBALS['cv_t_options']['gtm_server_side_field_cust_match_container_api_key'] );

/* ---- Test id from the constant (last: a constant cannot be removed) ------ */

echo "\nTest id\n";

cv_t_request( false );
cv_t_check( 'a signed request whose test id cannot be read holds nothing', cv_t_all( cv_t_answers(), false ) );
// The same request, after the helper defines the constant on `init`: the
// remembered "no id" from the earlier read must not win over it.
$lookups = $GLOBALS['cv_t_lookups'];
define( 'CHECKVIEW_TEST_ID', TEST_UUID );
cv_t_check( 'the test id is taken from CHECKVIEW_TEST_ID once the helper sets it, in the same request', cv_t_all( cv_t_answers(), true ) );
cv_t_check( 'and reading the constant does no lookup', $lookups === $GLOBALS['cv_t_lookups'] );

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";

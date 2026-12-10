<?php
/**
 * Tests that a value a CheckView test request forces on an option (Stripe
 * test mode, the Turnstile skip list) is never written to the database when
 * another plugin saves that option during the request.
 *
 * Self-contained: WordPress is stubbed below with its real option and filter
 * rules, so this runs with plain PHP (8.0+) from the plugin root:
 *
 *     php tests/forced-option-save-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with WordPress stubs; not shipped (see .distignore).

// Command line only: if a copy of this file reaches a site (deploys installed
// branch zips that carried it), a web request must not run it.
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 ); // Non-zero so a shell run under phpdbg or php-cgi fails instead of passing.
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'CHECKVIEW_INC_DIR', dirname( __DIR__ ) . '/includes/' );

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/* ---- WordPress stubs: filters and options as core implements them ------- */

class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}
class CheckView {}

/** Hook => priority => callbacks. */
$GLOBALS['cv_t_filters'] = array();
/** The options table: name => serialized value. */
$GLOBALS['cv_t_db'] = array();
/** Number of writes to the options table, by name. */
$GLOBALS['cv_t_writes'] = array();

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['cv_t_filters'][ $hook ][ $prio ][] = array( $cb, $args );
	return true;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	return add_filter( $hook, $cb, $prio, $args );
}
function apply_filters( $hook, $value, ...$rest ) {
	$by_prio = $GLOBALS['cv_t_filters'][ $hook ] ?? array();
	ksort( $by_prio, SORT_NUMERIC );
	foreach ( $by_prio as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$all   = array_merge( array( $value ), $rest );
			$value = call_user_func_array( $entry[0], array_slice( $all, 0, $entry[1] ) );
		}
	}
	return $value;
}
function maybe_serialize( $data ) {
	return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data;
}
/** As core: a missing option returns the default and skips `option_{$name}`. */
function get_option( $name, $default = false ) {
	if ( ! array_key_exists( $name, $GLOBALS['cv_t_db'] ) ) {
		return apply_filters( "default_option_{$name}", $default, $name, func_num_args() > 1 );
	}
	return apply_filters( "option_{$name}", unserialize( $GLOBALS['cv_t_db'][ $name ] ), $name );
}
/**
 * As core: the option's own pre_update filter, then the one for all options,
 * then nothing is written when new equals old. A missing option is added.
 * (Core also returns false when the row it writes is identical; the stored
 * content is the same either way.)
 */
function update_option( $name, $value, $autoload = null ) {
	$old_value = get_option( $name );
	$value     = apply_filters( "pre_update_option_{$name}", $value, $old_value, $name );
	$value     = apply_filters( 'pre_update_option', $value, $name, $old_value );
	if ( $value === $old_value || maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
		return false;
	}
	$GLOBALS['cv_t_db'][ $name ]     = serialize( $value );
	$GLOBALS['cv_t_writes'][ $name ] = ( $GLOBALS['cv_t_writes'][ $name ] ?? 0 ) + 1;
	return true;
}

/* ---- Code under test ---------------------------------------------------- */

require CHECKVIEW_INC_DIR . 'woocommercehelper/class-checkview-woo-automated-testing.php';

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
/** A new request: no filters, and the given options in the database. */
function cv_t_request( array $options ) {
	$unforced = new ReflectionProperty( 'Checkview_Woo_Automated_Testing', 'unforced_option_reads' );
	if ( PHP_VERSION_ID < 80100 ) { // CI runs 8.0; deprecated (no effect) since 8.1.
		$unforced->setAccessible( true );
	}
	$unforced->setValue( null, array() );
	$GLOBALS['cv_t_filters'] = array();
	$GLOBALS['cv_t_db']      = array();
	$GLOBALS['cv_t_writes']  = array();
	foreach ( $options as $name => $value ) {
		$GLOBALS['cv_t_db'][ $name ] = serialize( $value );
	}
}
function cv_t_stored( $name ) {
	return array_key_exists( $name, $GLOBALS['cv_t_db'] ) ? unserialize( $GLOBALS['cv_t_db'][ $name ] ) : null;
}
/** The helper's forcing of Stripe test mode, with the callbacks checkview_test_mode() registers. */
function cv_t_force_stripe() {
	Checkview_Woo_Automated_Testing::checkview_force_option_for_request(
		'woocommerce_stripe_settings',
		array( 'Checkview_Woo_Automated_Testing', 'checkview_force_stripe_test_mode' ),
		array( 'Checkview_Woo_Automated_Testing', 'checkview_restore_stripe_test_mode' )
	);
}
/** The helper's forcing of the Turnstile skip list, with the callbacks checkview_test_mode() registers. */
function cv_t_force_turnstile() {
	Checkview_Woo_Automated_Testing::checkview_force_option_for_request(
		'cfturnstile_selected_payment_methods',
		array( 'Checkview_Woo_Automated_Testing', 'checkview_force_turnstile_payment_methods' ),
		array( 'Checkview_Woo_Automated_Testing', 'checkview_restore_turnstile_payment_methods' )
	);
}
/** What WooCommerce Stripe does from the storefront: read, change one key, save it all. */
function cv_t_stripe_plugin_saves( $key = 'stripe_upe_payment_method_order', $new = array( 'card', 'link' ) ) {
	$settings         = get_option( 'woocommerce_stripe_settings' );
	$settings[ $key ] = $new;
	return update_option( 'woocommerce_stripe_settings', $settings );
}

const LIVE_SETTINGS = array(
	'enabled'         => 'yes',
	'testmode'        => 'no',
	'publishable_key' => 'pk_live_x',
);

/* ---- The control: the bug this guards against --------------------------- */

cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
add_filter(
	'option_woocommerce_stripe_settings',
	function ( $value ) {
		$value['testmode'] = 'yes';
		return $value;
	}
);
cv_t_stripe_plugin_saves();
cv_t_check( 'control: a bare option filter plus a Stripe save writes test mode to the database', 'yes' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

/* ---- Stripe test mode ---------------------------------------------------- */

cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
cv_t_force_stripe();
cv_t_check( 'a test request reads Stripe in test mode', 'yes' === get_option( 'woocommerce_stripe_settings' )['testmode'] );
cv_t_check( 'reading does not write', array() === $GLOBALS['cv_t_writes'] );

$saved = cv_t_stripe_plugin_saves();
cv_t_check( "the Stripe plugin's own change is saved", true === $saved && array( 'card', 'link' ) === cv_t_stored( 'woocommerce_stripe_settings' )['stripe_upe_payment_method_order'] );
cv_t_check( 'the stored mode stays live after that save', 'no' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );
cv_t_check( 'the live key is untouched', 'pk_live_x' === cv_t_stored( 'woocommerce_stripe_settings' )['publishable_key'] );
cv_t_check( 'the request still reads test mode after the save', 'yes' === get_option( 'woocommerce_stripe_settings' )['testmode'] );

cv_t_stripe_plugin_saves( 'express_checkout_button_locations', array( 'cart' ) );
cv_t_stripe_plugin_saves( 'pmc_enabled', 'yes' );
cv_t_check( 'the stored mode stays live after several saves in one request', 'no' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );
cv_t_check( 'every one of those changes is stored', 'yes' === cv_t_stored( 'woocommerce_stripe_settings' )['pmc_enabled'] && array( 'cart' ) === cv_t_stored( 'woocommerce_stripe_settings' )['express_checkout_button_locations'] );

// A plugin that saves back exactly what it read changes nothing.
cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
cv_t_force_stripe();
update_option( 'woocommerce_stripe_settings', get_option( 'woocommerce_stripe_settings' ) );
cv_t_check( 'saving back what was read leaves the stored settings as they were', LIVE_SETTINGS === cv_t_stored( 'woocommerce_stripe_settings' ) );

// A store that really is in test mode stays in test mode.
cv_t_request( array( 'woocommerce_stripe_settings' => array( 'testmode' => 'yes' ) + LIVE_SETTINGS ) );
cv_t_force_stripe();
cv_t_stripe_plugin_saves();
cv_t_check( 'a store already in test mode stays in test mode', 'yes' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

// Stored settings that never had the key do not gain it.
cv_t_request( array( 'woocommerce_stripe_settings' => array( 'enabled' => 'yes' ) ) );
cv_t_force_stripe();
cv_t_stripe_plugin_saves();
cv_t_check( 'settings stored without a mode do not gain one', ! array_key_exists( 'testmode', cv_t_stored( 'woocommerce_stripe_settings' ) ) );

// Another plugin's own pre_update filter still runs, and cannot re-add the forced value.
cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
add_filter(
	'pre_update_option_woocommerce_stripe_settings',
	function ( $value, $old_value ) {
		$value['testmode'] = $old_value['testmode']; // Copies what it read: the forced value.
		$value['seen_by'] = 'other-plugin';
		return $value;
	},
	999,
	2
);
cv_t_force_stripe();
cv_t_stripe_plugin_saves();
cv_t_check( "another plugin's pre_update filter still applies", 'other-plugin' === cv_t_stored( 'woocommerce_stripe_settings' )['seen_by'] );
cv_t_check( 'and the stored mode is still live', 'no' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

// The filter WordPress runs for ALL options comes after the option's own, and
// one that copies the value it was handed as "old" would re-add the forced mode.
cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
add_filter(
	'pre_update_option',
	function ( $value, $name, $old_value ) {
		if ( 'woocommerce_stripe_settings' === $name ) {
			$value['testmode'] = $old_value['testmode'];
		}
		return $value;
	},
	10,
	3
);
cv_t_force_stripe();
cv_t_stripe_plugin_saves();
cv_t_check( 'a filter on all options that copies the forced mode back does not get it saved', 'no' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

// No Stripe settings stored yet: nothing was forced, so the saver's own value is kept.
cv_t_request( array() );
cv_t_force_stripe();
update_option(
	'woocommerce_stripe_settings',
	array(
		'enabled'  => 'yes',
		'testmode' => 'yes',
	)
);
cv_t_check( "with no settings stored yet, the saver's own mode is saved as given", 'yes' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

// A read that throws while the stored value is fetched does not leave the forcing off.
cv_t_request( array( 'woocommerce_stripe_settings' => LIVE_SETTINGS ) );
$GLOBALS['cv_t_throw'] = false;
add_filter(
	'option_woocommerce_stripe_settings',
	function ( $value ) {
		if ( $GLOBALS['cv_t_throw'] ) {
			throw new RuntimeException( 'another plugin failed' );
		}
		return $value;
	},
	5
);
cv_t_force_stripe();
$GLOBALS['cv_t_throw'] = true;
try {
	apply_filters( 'pre_update_option_woocommerce_stripe_settings', array( 'testmode' => 'yes' ), array(), 'woocommerce_stripe_settings' );
	$threw = false;
} catch ( RuntimeException $e ) {
	$threw = true;
}
$GLOBALS['cv_t_throw'] = false;
cv_t_check( 'after a read that threw, the request still reads test mode', $threw && 'yes' === get_option( 'woocommerce_stripe_settings' )['testmode'] );
cv_t_stripe_plugin_saves();
cv_t_check( 'and a later save still keeps the stored mode', 'no' === cv_t_stored( 'woocommerce_stripe_settings' )['testmode'] );

// Settings stored as something other than an array do not break the request.
cv_t_request( array( 'woocommerce_stripe_settings' => '' ) );
cv_t_force_stripe();
cv_t_check( 'stored settings that are not an array read as test mode', array( 'testmode' => 'yes' ) === get_option( 'woocommerce_stripe_settings' ) );
cv_t_stripe_plugin_saves();
cv_t_check( 'and a save then stores no mode', is_array( cv_t_stored( 'woocommerce_stripe_settings' ) ) && ! array_key_exists( 'testmode', cv_t_stored( 'woocommerce_stripe_settings' ) ) );

// A non-array value passes through.
cv_t_check( 'a non-array value being saved is left alone', 'x' === Checkview_Woo_Automated_Testing::checkview_restore_stripe_test_mode( 'x', LIVE_SETTINGS ) );

/* ---- Turnstile skip list ------------------------------------------------- */

cv_t_request( array( 'cfturnstile_selected_payment_methods' => array( 'paypal' ) ) );
cv_t_force_turnstile();
cv_t_check( 'a test request reads checkview in the Turnstile skip list', in_array( 'checkview', get_option( 'cfturnstile_selected_payment_methods' ), true ) );
$methods   = get_option( 'cfturnstile_selected_payment_methods' );
$methods[] = 'cod';
update_option( 'cfturnstile_selected_payment_methods', $methods );
cv_t_check( 'a save during the request stores the list without checkview', array( 'paypal', 'cod' ) === cv_t_stored( 'cfturnstile_selected_payment_methods' ) );

cv_t_request( array( 'cfturnstile_selected_payment_methods' => array( 'checkview', 'paypal' ) ) );
cv_t_force_turnstile();
$methods   = get_option( 'cfturnstile_selected_payment_methods' );
$methods[] = 'cod';
update_option( 'cfturnstile_selected_payment_methods', $methods );
cv_t_check( 'a stored list that already had checkview keeps it', array( 'checkview', 'paypal', 'cod' ) === cv_t_stored( 'cfturnstile_selected_payment_methods' ) );

cv_t_check(
	'a list with string keys keeps its keys',
	array( 'a' => 'paypal' ) === Checkview_Woo_Automated_Testing::checkview_restore_turnstile_payment_methods(
		array(
			'a' => 'paypal',
			'b' => 'checkview',
		),
		array( 'a' => 'paypal' )
	)
);

/* ---- The two options do not affect each other ---------------------------- */

cv_t_request(
	array(
		'woocommerce_stripe_settings'          => LIVE_SETTINGS,
		'cfturnstile_selected_payment_methods' => array( 'paypal' ),
	)
);
cv_t_force_stripe();
cv_t_force_turnstile();
cv_t_stripe_plugin_saves();
cv_t_check( 'a Stripe save leaves the request still reading checkview in the Turnstile list', in_array( 'checkview', get_option( 'cfturnstile_selected_payment_methods' ), true ) );
cv_t_check( 'and writes nothing to the Turnstile option', ! isset( $GLOBALS['cv_t_writes']['cfturnstile_selected_payment_methods'] ) );

/* ---- Summary ------------------------------------------------------------ */

$GLOBALS['cv_t_done'] = true;
echo "\n$cv_t_count checks, $cv_t_failures failed\n";
exit( $cv_t_failures ? 1 : 0 );

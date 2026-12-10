<?php
/**
 * Tests that CheckView test orders stay out of the order-sync plugins the
 * webhook filter cannot reach: WooCommerce AvaTax, ShipStation for
 * WooCommerce, MyWorks Sync for QuickBooks Online and Kit (ConvertKit) for
 * WooCommerce. A real customer order
 * must be handled exactly as before.
 *
 * Self-contained: WordPress and WooCommerce are stubbed below, so this runs
 * with plain PHP (8.0+) from the plugin root:
 *
 *     php tests/order-sync-guard-test.php
 *     CV_T_NO_MYWORKS=1 php tests/order-sync-guard-test.php
 *     CV_T_NO_KIT=1 php tests/order-sync-guard-test.php
 *
 * The second and third forms are a store without MyWorks Sync and one
 * without Kit for WooCommerce (a class cannot be unloaded, so each is a
 * separate run).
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
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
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

/* ---- WordPress hooks: the parts of WP_Hook the guard relies on ---------- */

/**
 * Runs priorities in ascending order and looks the callbacks up when it
 * reaches each priority, as WP_Hook does: a callback removed from a later
 * priority while the hook runs is skipped, and one added at a priority the
 * run has already passed is not called in that run.
 */
class WP_Hook {
	public $callbacks = array();
	public function add( $cb, $priority, $accepted_args ) {
		$this->callbacks[ $priority ][ cv_t_callback_id( $cb ) ] = array(
			'function'      => $cb,
			'accepted_args' => $accepted_args,
		);
		ksort( $this->callbacks, SORT_NUMERIC );
	}
	public function remove( $cb, $priority ) {
		$id = cv_t_callback_id( $cb );
		if ( ! isset( $this->callbacks[ $priority ][ $id ] ) ) {
			return false;
		}
		unset( $this->callbacks[ $priority ][ $id ] );
		if ( ! $this->callbacks[ $priority ] ) {
			unset( $this->callbacks[ $priority ] );
		}
		return true;
	}
	public function run( array $args ) {
		$last = null;
		while ( true ) {
			$next = null;
			foreach ( array_keys( $this->callbacks ) as $priority ) {
				if ( ( null === $last || $priority > $last ) && ( null === $next || $priority < $next ) ) {
					$next = $priority;
				}
			}
			if ( null === $next ) {
				return;
			}
			$last = $next;
			foreach ( $this->callbacks[ $next ] as $entry ) {
				call_user_func_array( $entry['function'], array_slice( $args, 0, $entry['accepted_args'] ) );
			}
		}
	}
}
function cv_t_callback_id( $cb ) {
	if ( is_string( $cb ) ) {
		return $cb;
	}
	if ( is_array( $cb ) ) {
		return ( is_object( $cb[0] ) ? spl_object_hash( $cb[0] ) : $cb[0] ) . '::' . $cb[1];
	}
	return spl_object_hash( $cb );
}

$GLOBALS['wp_filter']         = array();
$GLOBALS['wp_current_filter'] = array();

function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
	}
	$GLOBALS['wp_filter'][ $hook ]->add( $cb, $priority, $accepted_args );
	return true;
}
function add_filter( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	return add_action( $hook, $cb, $priority, $accepted_args );
}
function remove_action( $hook, $cb, $priority = 10 ) {
	return isset( $GLOBALS['wp_filter'][ $hook ] ) && $GLOBALS['wp_filter'][ $hook ]->remove( $cb, $priority );
}
function do_action( $hook, ...$args ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		return;
	}
	$GLOBALS['wp_current_filter'][] = $hook;
	$GLOBALS['wp_filter'][ $hook ]->run( $args );
	array_pop( $GLOBALS['wp_current_filter'] );
}
function current_filter() {
	return end( $GLOBALS['wp_current_filter'] );
}
function doing_action( $hook = null ) {
	return false;
}
function is_wp_error( $thing ) {
	return false;
}
function __( $text, $domain = 'default' ) {
	return $text;
}

/* ---- Other WordPress / WooCommerce stubs -------------------------------- */

class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}

$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}
function get_user_meta( $user_id, $key = '', $single = false ) {
	return '';
}
$GLOBALS['cv_t_ajax'] = false;
function wp_doing_ajax() {
	return $GLOBALS['cv_t_ajax'];
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function wp_unslash( $value ) {
	return $value;
}

class WC_Order {}
class WC_Order_Refund {}

$GLOBALS['cv_t_db']           = array();
$GLOBALS['cv_t_next_id']      = 100;
$GLOBALS['cv_t_list_queries'] = 0;
$GLOBALS['cv_t_order_loads']  = 0;

class CV_T_Order extends WC_Order {
	public $id;
	public $data;
	public function __construct( array $data, $id ) {
		$this->id   = $id;
		$this->data = $data;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_meta( $key ) {
		return $this->data['meta'][ $key ] ?? '';
	}
	public function update_meta_data( $key, $value ) {
		$this->data['meta'][ $key ] = $value;
	}
	public function get_parent_id( $context = 'view' ) {
		return $this->data['parent'] ?? 0;
	}
	public function get_customer_id( $context = 'view' ) {
		return 0;
	}
	public function get_changes() {
		return $this->data['changes'] ?? array();
	}
}
function wc_get_order( $id ) {
	++$GLOBALS['cv_t_order_loads'];
	if ( ! isset( $GLOBALS['cv_t_db'][ $id ] ) ) {
		return false;
	}
	return new CV_T_Order( $GLOBALS['cv_t_db'][ $id ], $id );
}
/** The two marker queries of checkview_get_test_order_ids(). */
function wc_get_orders( $query ) {
	++$GLOBALS['cv_t_list_queries'];
	$GLOBALS['cv_t_queries'][] = $query;
	$after                     = isset( $query['date_created'] ) ? (int) ltrim( $query['date_created'], '>' ) : 0;
	$ids                       = array();
	foreach ( $GLOBALS['cv_t_db'] as $id => $row ) {
		if ( ( $row['created'] ?? time() ) <= $after ) {
			continue;
		}
		if ( isset( $query['meta_key'] ) ) {
			if ( ( $row['meta'][ $query['meta_key'] ] ?? '' ) === $query['meta_value'] ) {
				$ids[] = $id;
			}
		} elseif ( isset( $query['payment_method'] ) && $row['payment_method'] === $query['payment_method'] ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/** MyWorks Sync's admin object: the handlers it puts on the order hooks. */
if ( ! getenv( 'CV_T_NO_MYWORKS' ) ) {
	class MyWorks_WC_QBO_Sync_Admin {
		public $calls = array();
		public function myworks_wc_qbo_order_cancelled( $order_id = '' ) {
			$this->calls[] = 'cancelled:' . $order_id;
		}
		public function mw_qbo_wc_order_payment( $order_id = '' ) {
			$this->calls[] = 'payment:' . $order_id;
		}
		public function myworks_wc_qbo_sync_order_realtime( $order_id = '' ) {
			$this->calls[] = 'order:' . $order_id;
		}
		public function two_args( $order_id = '', $second = 'missing' ) {
			$this->calls[] = 'two:' . $order_id . ':' . $second;
		}
	}
}
/** Kit for WooCommerce: the two objects whose callbacks send to Kit. */
if ( ! getenv( 'CV_T_NO_KIT' ) ) {
	class CKWC_Order {
		public $calls = array();
		public function maybe_subscribe_customer( $order_id ) {
			$this->calls[] = 'subscribe:' . $order_id;
		}
		public function send_purchase_data_action( $order_id ) {
			$this->calls[] = 'purchase:' . $order_id;
		}
	}
	class CKWC_Abandoned_Cart {
		public $calls = array();
		public function store_abandoned_cart_email() {
			$this->calls[] = 'email';
		}
		public function clear_abandoned_cart( $order_id ) {
			$this->calls[] = 'clear:' . $order_id;
		}
	}
}
/** Any other plugin on the same hooks. */
class CV_T_Other_Plugin {
	public $calls = array();
	public function on_order( $order_id ) {
		$this->calls[] = current_filter() . ':' . $order_id;
	}
}

/* ---- Code under test ---------------------------------------------------- */

class CheckView {
	const PARAM_TEST_ID              = 'checkview_test_id';
	const META_TEST_USER             = '_checkview_test_user';
	const META_SUPPRESS_INTEGRATIONS = '_checkview_suppress_integrations';
}
require CHECKVIEW_INC_DIR . 'checkview-functions.php';
require CHECKVIEW_INC_DIR . 'woocommercehelper/class-checkview-woo-automated-testing.php';

function cv_t_new_helper() {
	return ( new ReflectionClass( 'Checkview_Woo_Automated_Testing' ) )->newInstanceWithoutConstructor();
}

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
function cv_t_order( array $meta = array(), $payment_method = 'stripe' ) {
	$id                        = $GLOBALS['cv_t_next_id']++;
	$GLOBALS['cv_t_db'][ $id ] = array(
		'payment_method' => $payment_method,
		'meta'           => $meta,
	);
	return $id;
}
/** A test order whose test ran with Disable Actions on, after the test's options are gone. */
function cv_t_held_test_order() {
	return cv_t_order(
		array(
			CheckView::PARAM_TEST_ID              => TEST_UUID,
			CheckView::META_SUPPRESS_INTEGRATIONS => TEST_UUID,
			'payment_made_by'                     => 'checkview',
		),
		'checkview'
	);
}
/** A test order whose test ran with Disable Actions off. */
function cv_t_open_test_order() {
	return cv_t_order(
		array(
			CheckView::PARAM_TEST_ID => OTHER_UUID,
			'payment_made_by'        => 'checkview',
		),
		'checkview'
	);
}
function cv_t_logged( $needle ) {
	foreach ( Checkview_Admin_Logs::$lines as $line ) {
		if ( false !== strpos( $line, $needle ) ) {
			return true;
		}
	}
	return false;
}
/** Callbacks of the given object on a hook, as "priority:method:accepted_args". */
function cv_t_registered( $hook, $object ) {
	$out = array();
	if ( isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				if ( is_array( $entry['function'] ) && $entry['function'][0] === $object ) {
					$out[] = $priority . ':' . $entry['function'][1] . ':' . $entry['accepted_args'];
				}
			}
		}
	}
	return $out;
}
function cv_t_reset_hooks() {
	$GLOBALS['wp_filter']       = array();
	$GLOBALS['wp_current_filter'] = array();
}

$held_id = cv_t_held_test_order();
$open_id = cv_t_open_test_order();
$real_id = cv_t_order();

/* ---- AvaTax ------------------------------------------------------------- */

echo "\nAvaTax (wc_avatax_record_order_calculation)\n";
$woo = cv_t_new_helper();

cv_t_check( 'a held-back test order is not recorded', false === $woo->checkview_avatax_record_order_calculation( true, wc_get_order( $held_id ) ) );
cv_t_check( 'that is written to the CheckView log', cv_t_logged( 'AvaTax: kept test order [' . $held_id . ']' ) );
cv_t_check( 'an order id works as well as an order object', false === $woo->checkview_avatax_record_order_calculation( true, $held_id ) );
cv_t_check( 'a real customer order is recorded', true === $woo->checkview_avatax_record_order_calculation( true, wc_get_order( $real_id ) ) );
cv_t_check( 'a test order with Disable Actions off is recorded', true === $woo->checkview_avatax_record_order_calculation( true, wc_get_order( $open_id ) ) );
cv_t_check( 'a store that records nothing stays that way', false === $woo->checkview_avatax_record_order_calculation( false, wc_get_order( $real_id ) ) );
cv_t_check( 'a call without an order changes nothing', true === $woo->checkview_avatax_record_order_calculation( true ) );

$GLOBALS['cv_t_options'][ 'disable_actions_' . OTHER_UUID ] = 'true';
cv_t_check( 'while its test still has Disable Actions set, the order is not recorded', false === $woo->checkview_avatax_record_order_calculation( true, wc_get_order( $open_id ) ) );
unset( $GLOBALS['cv_t_options'][ 'disable_actions_' . OTHER_UUID ] );

$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch lets a test order through', true === $woo->checkview_avatax_record_order_calculation( true, wc_get_order( $held_id ) ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

/* ---- ShipStation -------------------------------------------------------- */

echo "\nShipStation (woocommerce_shipstation_export_order)\n";
$woo           = cv_t_new_helper();
$real_page     = array();
$gateway_only  = cv_t_order( array(), 'checkview' );
$meta_only     = cv_t_order( array( 'payment_made_by' => 'checkview' ) );
for ( $i = 0; $i < 50; $i++ ) {
	$real_page[] = cv_t_order();
}
$GLOBALS['cv_t_list_queries'] = 0;
$GLOBALS['cv_t_order_loads']  = 0;
$GLOBALS['cv_t_queries']      = array();

$exported = array();
foreach ( array_merge( $real_page, array( $held_id, $open_id, $gateway_only, $meta_only ) ) as $id ) {
	if ( $woo->checkview_shipstation_export_order( true, $id ) ) {
		$exported[] = $id;
	}
}
cv_t_check( 'all 50 real orders on the page are exported', $exported === $real_page );
cv_t_check( 'a held-back test order is skipped', ! in_array( $held_id, $exported, true ) );
cv_t_check( 'a test order with Disable Actions off is skipped too (marker, like REST lists)', ! in_array( $open_id, $exported, true ) );
cv_t_check( 'an order paid with the CheckView gateway is skipped', ! in_array( $gateway_only, $exported, true ) );
cv_t_check( 'an order marked payment_made_by = checkview is skipped', ! in_array( $meta_only, $exported, true ) );
cv_t_check( 'the page cost two list queries and no order loads', 2 === $GLOBALS['cv_t_list_queries'] && 0 === $GLOBALS['cv_t_order_loads'] );
$bounded = array_filter(
	$GLOBALS['cv_t_queries'],
	function ( $query ) {
		return isset( $query['date_created'] ) && abs( (int) ltrim( $query['date_created'], '>' ) - ( time() - WEEK_IN_SECONDS ) ) <= 5;
	}
);
cv_t_check( 'both list queries only read orders created in the last week', 2 === count( $GLOBALS['cv_t_queries'] ) && 2 === count( $bounded ) );
cv_t_check( 'the skip is written to the CheckView log', cv_t_logged( 'ShipStation: kept test order [' . $held_id . ']' ) );
cv_t_check( 'a numeric string id is matched', false === $woo->checkview_shipstation_export_order( true, (string) $held_id ) );
cv_t_check( 'an order another filter already declined stays declined', false === $woo->checkview_shipstation_export_order( false, $real_id ) );
cv_t_check( 'a call without an id changes nothing', true === $woo->checkview_shipstation_export_order( true ) );
cv_t_check( 'a non-numeric id changes nothing', true === $woo->checkview_shipstation_export_order( true, 'abc' ) );

// Known limit: a test order that was never cleaned up and is older than the lookup reads.
$woo                                 = cv_t_new_helper();
$stale_id                            = cv_t_order( array( 'payment_made_by' => 'checkview' ), 'checkview' );
$GLOBALS['cv_t_db'][ $stale_id ]['created'] = time() - 30 * DAY_IN_SECONDS;
cv_t_check( 'a marker order left over from a month ago is outside the lookup (exported)', true === $woo->checkview_shipstation_export_order( true, $stale_id ) );
cv_t_check( 'a fresh test order in the same request is still skipped', false === $woo->checkview_shipstation_export_order( true, $held_id ) );

$woo = cv_t_new_helper();
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
$GLOBALS['cv_t_list_queries']                          = 0;
cv_t_check( 'the kill switch exports a test order', true === $woo->checkview_shipstation_export_order( true, $held_id ) && 0 === $GLOBALS['cv_t_list_queries'] );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

$woo                     = cv_t_new_helper();
$GLOBALS['cv_t_queries'] = array();
$rest_args               = $woo->checkview_exclude_test_orders_from_rest( array(), null );
$unbounded               = array_filter(
	$GLOBALS['cv_t_queries'],
	function ( $query ) {
		return ! isset( $query['date_created'] );
	}
);
cv_t_check( 'the WooCommerce REST list guard still looks at orders of any age (two queries, no date bound)', 2 === count( $GLOBALS['cv_t_queries'] ) && 2 === count( $unbounded ) && in_array( $stale_id, $rest_args['exclude'], true ) );

/* ---- Kit (ConvertKit) for WooCommerce ----------------------------------- */

echo "\nKit for WooCommerce: subscribing the customer (any request)\n";
$woo                         = cv_t_new_helper();
Checkview_Admin_Logs::$lines = array();

cv_t_check( 'the customer of a held-back test order is not subscribed', false === $woo->checkview_kit_should_opt_in_customer( true, $held_id ) );
cv_t_check( 'that is written to the CheckView log', cv_t_logged( 'Kit: kept the customer of test order [' . $held_id . '] off the Kit list.' ) );
cv_t_check( 'a test order whose test ran with Disable Actions off is subscribed as before', true === $woo->checkview_kit_should_opt_in_customer( true, $open_id ) );
cv_t_check( 'a real customer order is subscribed as before', true === $woo->checkview_kit_should_opt_in_customer( true, $real_id ) );
cv_t_check( 'an order Kit already decided not to subscribe stays that way', false === $woo->checkview_kit_should_opt_in_customer( false, $real_id ) );
cv_t_check( 'no order id: Kit keeps its own answer', true === $woo->checkview_kit_should_opt_in_customer( true, 0 ) );
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch lets a test order through', true === $woo->checkview_kit_should_opt_in_customer( true, $held_id ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

echo "\nKit for WooCommerce: purchase data (Kit's own \"already sent\" record on the test order)\n";
$mark  = new ReflectionMethod( 'Checkview_Woo_Automated_Testing', 'checkview_kit_mark_purchase_sent' );
if ( PHP_VERSION_ID < 80100 ) {
	$mark->setAccessible( true ); // Private methods need it before PHP 8.1.
}
$order = new CV_T_Order( array( 'meta' => array() ), 900 );
$mark->invoke( $woo, $order );
if ( getenv( 'CV_T_NO_KIT' ) ) {
	cv_t_check( 'a store without Kit: nothing is written', array() === $order->data['meta'] );
} else {
	// Kit's purchase_data_sent(): the flag is 'yes' and the id key exists.
	cv_t_check( 'the order is marked as sent the way Kit checks it', 'yes' === $order->get_meta( 'ckwc_purchase_data_sent' ) && array_key_exists( 'ckwc_purchase_data_id', $order->data['meta'] ) );
	$sent = new CV_T_Order( array( 'meta' => array( 'ckwc_purchase_data_sent' => 'yes', 'ckwc_purchase_data_id' => '4321' ) ), 901 );
	$mark->invoke( $woo, $sent );
	cv_t_check( 'an order Kit already recorded keeps its Kit purchase id', '4321' === $sent->get_meta( 'ckwc_purchase_data_id' ) );
	$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
	$order = new CV_T_Order( array( 'meta' => array() ), 902 );
	$mark->invoke( $woo, $order );
	cv_t_check( 'the kill switch writes nothing', array() === $order->data['meta'] );
	unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );
}

echo "\nKit for WooCommerce: a sub-order made outside the test request (marketplace / order splitting)\n";
$kit_on = ! getenv( 'CV_T_NO_KIT' );
$woo    = cv_t_new_helper();
Checkview_Admin_Logs::$lines = array();
$child  = new CV_T_Order( array( 'meta' => array(), 'parent' => $held_id ), 0 );
$woo->checkview_inherit_suppression_from_parent( $child );
cv_t_check( 'the sub-order gets the stamp and the suppression record', TEST_UUID === $child->get_meta( CheckView::PARAM_TEST_ID ) && TEST_UUID === $child->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) );
cv_t_check( $kit_on ? 'and Kit\'s purchase record' : 'a store without Kit: no Kit record', $kit_on === ( 'yes' === $child->get_meta( 'ckwc_purchase_data_sent' ) && array_key_exists( 'ckwc_purchase_data_id', $child->data['meta'] ) ) );

// A plugin already copied the parent's stamp and record onto the sub-order.
$copied = new CV_T_Order(
	array(
		'meta'   => array(
			CheckView::PARAM_TEST_ID              => TEST_UUID,
			CheckView::META_SUPPRESS_INTEGRATIONS => TEST_UUID,
		),
		'parent' => $held_id,
	),
	0
);
Checkview_Admin_Logs::$lines = array();
$woo->checkview_inherit_suppression_from_parent( $copied );
cv_t_check( $kit_on ? 'stamp and record already copied by a plugin: Kit\'s record is still added' : 'stamp and record already copied, no Kit: nothing added', $kit_on === ( 'yes' === $copied->get_meta( 'ckwc_purchase_data_sent' ) ) );
cv_t_check( 'and no "Copied CheckView" line, since no CheckView meta was copied', ! cv_t_logged( 'Copied CheckView' ) );

$child = new CV_T_Order( array( 'meta' => array(), 'parent' => $open_id ), 0 );
$woo->checkview_inherit_suppression_from_parent( $child );
cv_t_check( 'a sub-order of a test that ran with Disable Actions off: no Kit record', '' === $child->get_meta( 'ckwc_purchase_data_sent' ) );

$other_test = new CV_T_Order( array( 'meta' => array( CheckView::PARAM_TEST_ID => OTHER_UUID ), 'parent' => $held_id ), 0 );
$woo->checkview_inherit_suppression_from_parent( $other_test );
cv_t_check( 'a sub-order carrying another test\'s stamp is left as it is', array( CheckView::PARAM_TEST_ID => OTHER_UUID ) === $other_test->data['meta'] );

$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
$child = new CV_T_Order( array( 'meta' => array(), 'parent' => $held_id ), 0 );
cv_t_new_helper()->checkview_inherit_suppression_from_parent( $child );
cv_t_check( 'kill switch on: stamp and record are copied, Kit\'s record is not', TEST_UUID === $child->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) && '' === $child->get_meta( 'ckwc_purchase_data_sent' ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

echo "\nKit for WooCommerce: kill-switch for the test's own requests\n";
/** Kit's callbacks plus another plugin's, as Kit 2.2.6 registers them. */
function cv_t_boot_kit() {
	cv_t_reset_hooks();
	$other = new CV_T_Other_Plugin();
	add_action( 'woocommerce_order_status_changed', array( $other, 'on_order' ), 10, 1 );
	if ( getenv( 'CV_T_NO_KIT' ) ) {
		return array( null, null, $other );
	}
	$order = new CKWC_Order();
	$cart  = new CKWC_Abandoned_Cart();
	add_action( 'woocommerce_checkout_update_order_meta', array( $order, 'maybe_subscribe_customer' ), 99999, 1 );
	add_action( 'woocommerce_order_status_changed', array( $order, 'maybe_subscribe_customer' ), 99999, 3 );
	add_action( 'woocommerce_order_status_changed', array( $order, 'send_purchase_data_action' ), 99999, 3 );
	add_action( 'wp_ajax_nopriv_ckwc_abandoned_cart_email', array( $cart, 'store_abandoned_cart_email' ), 10, 1 );
	add_action( 'woocommerce_checkout_order_processed', array( $cart, 'clear_abandoned_cart' ), 10, 3 );
	return array( $order, $cart, $other );
}
function cv_t_run_kit_hooks( $order_id ) {
	do_action( 'woocommerce_checkout_update_order_meta', $order_id );
	do_action( 'woocommerce_order_status_changed', $order_id, 'pending', 'processing' );
	do_action( 'wp_ajax_nopriv_ckwc_abandoned_cart_email' );
	do_action( 'woocommerce_checkout_order_processed', $order_id, array(), null );
}

// The checkout's admin-ajax call: the test id comes from the request.
$GLOBALS['cv_t_ajax']                                 = true;
$_REQUEST                                             = array( CheckView::PARAM_TEST_ID => TEST_UUID );
$GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] = 'true';
Checkview_Admin_Logs::$lines                          = array();

list( $kit_order, $kit_cart, $other ) = cv_t_boot_kit();
$woo                                  = cv_t_new_helper();
$woo->checkview_kit_killswitch();
cv_t_run_kit_hooks( $held_id );
if ( getenv( 'CV_T_NO_KIT' ) ) {
	cv_t_check( 'a store without Kit: nothing is removed or logged', array( 'woocommerce_order_status_changed:' . $held_id ) === $other->calls && ! cv_t_logged( 'Kit kill-switch' ) );
} else {
	cv_t_check( 'a test request with Disable Actions on: no Kit callback runs', array() === $kit_order->calls && array() === $kit_cart->calls );
	cv_t_check( 'another plugin on the same hook still runs', array( 'woocommerce_order_status_changed:' . $held_id ) === $other->calls );
	cv_t_check( 'the removal is logged with the count and the test', cv_t_logged( 'Kit kill-switch: removed 5 Kit for WooCommerce hook callback(s) for test [' . TEST_UUID . ']' ) );

	// Same request shape, Disable Actions off for that test.
	unset( $GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] );
	list( $kit_order, $kit_cart ) = cv_t_boot_kit();
	$woo->checkview_kit_killswitch();
	cv_t_run_kit_hooks( $held_id );
	cv_t_check( 'a test with Disable Actions off: Kit runs as before', array( 'subscribe:' . $held_id, 'subscribe:' . $held_id, 'purchase:' . $held_id ) === $kit_order->calls && array( 'email', 'clear:' . $held_id ) === $kit_cart->calls );

	// The kill switch.
	$GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] = 'true';
	$GLOBALS['cv_t_options']['cv_suppression_kill_switch']   = 'true';
	list( $kit_order ) = cv_t_boot_kit();
	$woo->checkview_kit_killswitch();
	cv_t_run_kit_hooks( $real_id );
	cv_t_check( 'the kill switch leaves Kit alone', 3 === count( $kit_order->calls ) );
	unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

	// Not a test request: a front-end request with no CHECKVIEW_TEST_ID.
	$GLOBALS['cv_t_ajax'] = false;
	list( $kit_order ) = cv_t_boot_kit();
	$woo->checkview_kit_killswitch();
	cv_t_run_kit_hooks( $real_id );
	cv_t_check( 'a request that is not a test leaves Kit alone', 3 === count( $kit_order->calls ) );
}
$GLOBALS['cv_t_ajax'] = false;
$_REQUEST             = array();
unset( $GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] );

/* ---- MyWorks Sync for QuickBooks Online --------------------------------- */

if ( getenv( 'CV_T_NO_MYWORKS' ) ) {
	echo "\nA store without MyWorks Sync\n";
	cv_t_reset_hooks();
	$other = new CV_T_Other_Plugin();
	add_action( 'woocommerce_thankyou', array( $other, 'on_order' ) );
	$woo = cv_t_new_helper();
	$woo->checkview_guard_myworks_order_hooks();
	cv_t_check( 'no guard is registered on any hook', array( 'woocommerce_thankyou' ) === array_keys( $GLOBALS['wp_filter'] ) && array() === cv_t_registered( 'woocommerce_thankyou', $woo ) );
	do_action( 'woocommerce_thankyou', $held_id );
	cv_t_check( 'a test order runs the hook as before', array( 'woocommerce_thankyou:' . $held_id ) === $other->calls );

	echo "\n";
	$GLOBALS['cv_t_done'] = true;
	if ( $cv_t_failures ) {
		echo "$cv_t_failures of $cv_t_count checks FAILED\n";
		exit( 1 );
	}
	echo "All $cv_t_count checks passed\n";
	exit( 0 );
}

echo "\nMyWorks Sync (callbacks held while an order hook runs for a test order)\n";

/** Registers MyWorks (as an admin request has it when $admin is true) and another plugin, then the guard. */
function cv_t_boot_myworks( $admin = false ) {
	cv_t_reset_hooks();
	$mw                       = new MyWorks_WC_QBO_Sync_Admin();
	$other                    = new CV_T_Other_Plugin();
	add_action( 'woocommerce_payment_complete', array( $mw, 'mw_qbo_wc_order_payment' ) );
	add_action( 'woocommerce_thankyou', array( $mw, 'myworks_wc_qbo_sync_order_realtime' ), 10, 1 );
	add_action( 'woocommerce_thankyou', array( $mw, 'two_args' ), 20, 2 );
	add_action( 'woocommerce_order_status_cancelled', array( $mw, 'myworks_wc_qbo_order_cancelled' ) );
	if ( $admin ) {
		add_action( 'woocommerce_order_status_completed', array( $mw, 'myworks_wc_qbo_sync_order_realtime' ), 10, 1 );
		add_action( 'woocommerce_order_status_packed', array( $mw, 'myworks_wc_qbo_sync_order_realtime' ), 10, 1 );
	}
	foreach ( array( 'woocommerce_payment_complete', 'woocommerce_thankyou', 'woocommerce_order_status_completed' ) as $hook ) {
		add_action( $hook, array( $other, 'on_order' ) );
	}
	$woo = cv_t_new_helper();
	$woo->checkview_guard_myworks_order_hooks();
	return array( $woo, $mw, $other );
}

list( $woo, $mw, $other ) = cv_t_boot_myworks();
$before                   = cv_t_registered( 'woocommerce_thankyou', $mw );

do_action( 'woocommerce_payment_complete', $held_id );
do_action( 'woocommerce_thankyou', $held_id, 'extra' );
cv_t_check( 'a held-back test order reaches no MyWorks handler', array() === $mw->calls );
cv_t_check( 'other plugins on the same hooks still run for it', array( 'woocommerce_payment_complete:' . $held_id, 'woocommerce_thankyou:' . $held_id ) === $other->calls );
cv_t_check( 'the MyWorks callbacks are back afterwards, same priority and arguments', cv_t_registered( 'woocommerce_thankyou', $mw ) === $before && array( '10:mw_qbo_wc_order_payment:1' ) === cv_t_registered( 'woocommerce_payment_complete', $mw ) );
cv_t_check( 'that is written to the CheckView log', cv_t_logged( 'MyWorks Sync: held 2 callback(s) on woocommerce_thankyou for test order [' . $held_id . ']' ) );

do_action( 'woocommerce_payment_complete', $real_id );
do_action( 'woocommerce_thankyou', $real_id, 'extra' );
cv_t_check( 'a real order in the same request reaches every MyWorks handler', array( 'payment:' . $real_id, 'order:' . $real_id, 'two:' . $real_id . ':extra' ) === $mw->calls );

$mw->calls = array();
do_action( 'woocommerce_thankyou', $open_id, 'extra' );
cv_t_check( 'a test order with Disable Actions off reaches MyWorks', array( 'order:' . $open_id, 'two:' . $open_id . ':extra' ) === $mw->calls );

$mw->calls = array();
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
do_action( 'woocommerce_thankyou', $held_id, 'extra' );
cv_t_check( 'the kill switch lets a test order reach MyWorks', 2 === count( $mw->calls ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

// A parent order completing its sub-order: the same hook runs inside itself.
list( $woo, $mw, $other ) = cv_t_boot_myworks();
$sub_id                   = cv_t_held_test_order();
add_action(
	'woocommerce_payment_complete',
	function ( $order_id ) use ( $held_id, $sub_id ) {
		if ( $order_id === $held_id ) {
			do_action( 'woocommerce_payment_complete', $sub_id );
		}
	},
	5
);
do_action( 'woocommerce_payment_complete', $held_id );
cv_t_check( 'a test order and its sub-order (hook inside the same hook) reach no MyWorks handler', array() === $mw->calls );
cv_t_check( 'the callback is registered once afterwards', array( '10:mw_qbo_wc_order_payment:1' ) === cv_t_registered( 'woocommerce_payment_complete', $mw ) );
do_action( 'woocommerce_payment_complete', $real_id );
cv_t_check( 'a real order after that is pushed once', array( 'payment:' . $real_id ) === $mw->calls );

// A real order whose callback completes a test order, and the other way round.
list( $woo, $mw, $other ) = cv_t_boot_myworks();
add_action(
	'woocommerce_payment_complete',
	function ( $order_id ) use ( $held_id, $real_id ) {
		if ( $order_id === $real_id ) {
			do_action( 'woocommerce_payment_complete', $held_id );
		}
	},
	5
);
do_action( 'woocommerce_payment_complete', $real_id );
cv_t_check( 'a test order completed inside a real order\'s hook: only the real order is pushed', array( 'payment:' . $real_id ) === $mw->calls );

list( $woo, $mw, $other ) = cv_t_boot_myworks();
add_action(
	'woocommerce_payment_complete',
	function ( $order_id ) use ( $held_id, $real_id ) {
		if ( $order_id === $held_id ) {
			do_action( 'woocommerce_payment_complete', $real_id );
		}
	},
	5
);
do_action( 'woocommerce_payment_complete', $held_id );
cv_t_check( 'a real order completed inside a test order\'s hook is still pushed, the test order is not', array( 'payment:' . $real_id ) === $mw->calls );
cv_t_check( 'the callback is registered once afterwards', array( '10:mw_qbo_wc_order_payment:1' ) === cv_t_registered( 'woocommerce_payment_complete', $mw ) );

// A callback throws during a test order's run, so the release never runs.
list( $woo, $mw, $other ) = cv_t_boot_myworks();
add_action(
	'woocommerce_payment_complete',
	function ( $order_id ) use ( $held_id ) {
		if ( $order_id === $held_id ) {
			throw new Exception( 'another plugin failed' );
		}
	},
	5
);
try {
	do_action( 'woocommerce_payment_complete', $held_id );
} catch ( Exception $e ) {
	// WordPress leaves the hook on its stack here too.
}
do_action( 'woocommerce_payment_complete', $real_id );
do_action( 'woocommerce_payment_complete', $real_id );
cv_t_check( 'after a test order run that a callback aborted, each later real order still reaches MyWorks', array( 'payment:' . $real_id, 'payment:' . $real_id ) === $mw->calls );
$mw->calls = array();
try {
	do_action( 'woocommerce_payment_complete', $held_id );
} catch ( Exception $e ) {
	// Same failure again.
}
cv_t_check( 'and a later test order still does not', array() === $mw->calls );

// Admin requests: MyWorks also listens on the order status hooks.
list( $woo, $mw, $other ) = cv_t_boot_myworks( true );
do_action( 'woocommerce_order_status_completed', $held_id );
do_action( 'woocommerce_order_status_packed', $held_id );
cv_t_check( 'admin request: status hooks do not reach MyWorks for a test order (wc- prefixed and custom status)', array() === $mw->calls );
do_action( 'woocommerce_order_status_completed', $real_id );
do_action( 'woocommerce_order_status_packed', $real_id );
cv_t_check( 'admin request: a real order reaches MyWorks on both status hooks', array( 'order:' . $real_id, 'order:' . $real_id ) === $mw->calls );

list( $woo, $mw, $other ) = cv_t_boot_myworks( false );
cv_t_check( 'a hook MyWorks is not on gets no guard (status hooks on a storefront request)', array() === cv_t_registered( 'woocommerce_order_status_completed', $woo ) );
do_action( 'woocommerce_order_status_cancelled', $held_id );
do_action( 'woocommerce_order_status_cancelled', $real_id );
cv_t_check( 'the cancel hook MyWorks is on in every request: held for a test order, runs for a real one', array( 'cancelled:' . $real_id ) === $mw->calls );

cv_t_check( 'the guard sits first and last on the hook', array( PHP_INT_MIN . ':checkview_myworks_hold_for_test_order:1', PHP_INT_MAX . ':checkview_myworks_release:0' ) === cv_t_registered( 'woocommerce_thankyou', $woo ) );

// MyWorks active but its order callbacks are not where 3.0.3 puts them.
cv_t_reset_hooks();
Checkview_Admin_Logs::$lines = array();
$woo                         = cv_t_new_helper();
$woo->checkview_guard_myworks_order_hooks();
cv_t_check( 'outside a test request, finding no MyWorks callbacks is not logged', ! cv_t_logged( 'no order callbacks found' ) );
define( 'CHECKVIEW_TEST_ID', TEST_UUID );
$woo->checkview_guard_myworks_order_hooks();
cv_t_check( 'in a test request it is logged once per request', cv_t_logged( 'MyWorks Sync: no order callbacks found to guard for test [' . TEST_UUID . ']' ) && array() === $GLOBALS['wp_filter'] );

/* ---- Kit purchase record written by the test-order stamper -------------- */

echo "\nKit for WooCommerce: the test-order stamper writes Kit's record with the suppression record\n";
$stamp = new ReflectionMethod( 'Checkview_Woo_Automated_Testing', 'checkview_stamp_suppression' );
if ( PHP_VERSION_ID < 80100 ) {
	$stamp->setAccessible( true ); // Private methods need it before PHP 8.1.
}
$GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] = 'true';
$order = new CV_T_Order( array( 'meta' => array( CheckView::PARAM_TEST_ID => TEST_UUID ) ), 0 );
cv_t_check( 'the stamper records the suppression', true === $stamp->invoke( cv_t_new_helper(), $order ) && TEST_UUID === $order->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) );
cv_t_check( $kit_on ? 'and Kit\'s purchase record on the same object' : 'a store without Kit: no Kit record', $kit_on === ( 'yes' === $order->get_meta( 'ckwc_purchase_data_sent' ) && array_key_exists( 'ckwc_purchase_data_id', $order->data['meta'] ) ) );
unset( $GLOBALS['cv_t_options'][ 'disable_actions_' . TEST_UUID ] );
$order = new CV_T_Order( array( 'meta' => array( CheckView::PARAM_TEST_ID => TEST_UUID ) ), 0 );
cv_t_check( 'Disable Actions off: neither is written', false === $stamp->invoke( cv_t_new_helper(), $order ) && array( CheckView::PARAM_TEST_ID => TEST_UUID ) === $order->data['meta'] );

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";

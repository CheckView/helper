<?php
/**
 * Tests that a CheckView test order never sends WooCommerce's "new order"
 * alert to the store's phones (the WooCommerce mobile app), and that a real
 * customer order still does.
 *
 * Self-contained: WordPress and WooCommerce are stubbed below, so this runs
 * with plain PHP (8.0+) from the plugin root:
 *
 *     php tests/woo-push-alert-test.php
 *     CV_T_NO_PUSH=1 php tests/woo-push-alert-test.php
 *
 * The second form is a store whose WooCommerce does not have the feature.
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

const TEST_UUID = '1b4e28ba-2fa1-4d3b-8c5e-6a1f0b3c9d2e';

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/**
 * The parts of WP_Hook the guard relies on: priorities run in ascending order
 * and callbacks are looked up when a priority is reached, so one removed from
 * a later priority while the hook runs is skipped.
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
		unset( $this->callbacks[ $priority ][ cv_t_callback_id( $cb ) ] );
		if ( empty( $this->callbacks[ $priority ] ) ) {
			unset( $this->callbacks[ $priority ] );
		}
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
	return is_array( $cb ) ? spl_object_hash( $cb[0] ) . '::' . $cb[1] : spl_object_hash( $cb );
}
$GLOBALS['wp_filter']         = array();
$GLOBALS['wp_current_filter'] = array();
function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
	}
	$GLOBALS['wp_filter'][ $hook ]->add( $cb, $priority, $accepted_args );
}
function add_filter( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	add_action( $hook, $cb, $priority, $accepted_args );
}
function remove_action( $hook, $cb, $priority = 10 ) {
	$GLOBALS['wp_filter'][ $hook ]->remove( $cb, $priority );
}
function do_action( $hook, ...$args ) {
	if ( isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_current_filter'][] = $hook;
		$GLOBALS['wp_filter'][ $hook ]->run( $args );
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}
function current_filter() {
	return end( $GLOBALS['wp_current_filter'] );
}
$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}
function is_wp_error( $thing ) {
	return false;
}
class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}

class WC_Order {
	private $id;
	private $method;
	private $meta;
	private $email;
	public function __construct( $id, $method = 'nmipay', array $meta = array(), $email = 'shopper@example.com' ) {
		$this->id     = $id;
		$this->method = $method;
		$this->meta   = $meta;
		$this->email  = $email;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_payment_method( $context = 'view' ) {
		return $this->method;
	}
	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}
	public function get_billing_email( $context = 'view' ) {
		return $this->email;
	}
	public function get_parent_id( $context = 'view' ) {
		return 0;
	}
}

/** WooCommerce's trigger: the same two handlers and strict signatures as 11.3.2. */
class CV_T_Push_Trigger {
	public $alerts = array();
	public function register(): void {
		add_action( 'woocommerce_new_order', array( $this, 'on_new_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 4 );
	}
	public function on_new_order( int $order_id, WC_Order $order ): void {
		$this->alerts[] = 'new:' . $order_id;
	}
	public function on_order_status_changed( int $order_id, string $from, string $to, WC_Order $order ): void {
		$this->alerts[] = 'status:' . $order_id;
	}
}
if ( ! getenv( 'CV_T_NO_PUSH' ) ) {
	class_alias( 'CV_T_Push_Trigger', 'Automattic\WooCommerce\Internal\PushNotifications\Triggers\NewOrderNotificationTrigger' );
}
/** Another plugin on the same hooks, before and after WooCommerce's priority. */
class CV_T_Other_Plugin {
	public $calls = array();
	public function early( $order_id ) {
		$this->calls[] = 'early:' . $order_id;
	}
	public function late( $order_id ) {
		$this->calls[] = 'late:' . $order_id;
	}
}

class CheckView {
	const PARAM_TEST_ID              = 'checkview_test_id';
	const META_SUPPRESS_INTEGRATIONS = '_checkview_suppress_integrations';
}
require dirname( __DIR__ ) . '/includes/checkview-functions.php';
require dirname( __DIR__ ) . '/includes/woocommercehelper/class-checkview-woo-automated-testing.php';

$cv_t_failures = 0;
$cv_t_count    = 0;
function cv_t_check( $label, $ok ) {
	global $cv_t_failures, $cv_t_count;
	++$cv_t_count;
	$cv_t_failures += $ok ? 0 : 1;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
}
/** A fresh store: WooCommerce registers on init @ 10, the guard on init @ 99. */
function cv_t_boot() {
	$GLOBALS['wp_filter']        = array();
	Checkview_Admin_Logs::$lines = array();
	$push                        = new CV_T_Push_Trigger();
	$other                       = new CV_T_Other_Plugin();
	$push->register();
	foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed' ) as $hook ) {
		add_action( $hook, array( $other, 'early' ), 1 );
		add_action( $hook, array( $other, 'late' ), 20 );
	}
	$helper = ( new ReflectionClass( 'Checkview_Woo_Automated_Testing' ) )->newInstanceWithoutConstructor();
	$helper->checkview_guard_woo_push_alerts();
	return array( $push, $other );
}
function cv_t_place( WC_Order $order ) {
	do_action( 'woocommerce_new_order', $order->get_id(), $order );
	do_action( 'woocommerce_order_status_changed', $order->get_id(), 'pending', 'completed', $order );
}
/** Priority and accepted args of everything at WooCommerce's place on the two hooks. */
function cv_t_slots() {
	$slots = array();
	foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed' ) as $hook ) {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$slots[] = $hook . ':' . $priority . ':' . $entry['accepted_args'];
			}
		}
	}
	return $slots;
}

$real = new WC_Order( 10 );
$test = new WC_Order( 20, 'checkview' );
$card = new WC_Order( 30, 'stripe', array( 'payment_made_by' => 'checkview' ) );

if ( getenv( 'CV_T_NO_PUSH' ) ) {
	list( $push ) = cv_t_boot();
	$before       = count( $GLOBALS['wp_filter']['woocommerce_new_order']->callbacks );
	cv_t_place( $test );
	cv_t_check( 'a WooCommerce without the feature: no guard is added', 3 === $before );
	cv_t_check( 'and nothing is logged', array() === Checkview_Admin_Logs::$lines );
} else {
	list( $push, $other ) = cv_t_boot();
	cv_t_place( $real );
	cv_t_check( 'a real order alerts the store, both hooks', array( 'new:10', 'status:10' ) === $push->alerts );
	cv_t_check( 'a real order logs nothing', array() === Checkview_Admin_Logs::$lines );

	cv_t_place( $test );
	cv_t_check( 'a test order paid with the CheckView gateway does not', array( 'new:10', 'status:10' ) === $push->alerts );
	cv_t_check( 'other plugins still see the test order', array( 'early:20', 'late:20', 'early:20', 'late:20' ) === array_slice( $other->calls, 4 ) );
	cv_t_check( 'the skip is logged with the order id', false !== strpos( implode( "\n", Checkview_Admin_Logs::$lines ), 'no phone alert for test order [20]' ) );
	cv_t_place( $card );
	cv_t_check( 'a test order paid another way (Stripe test card) does not', array( 'new:10', 'status:10' ) === $push->alerts );

	cv_t_check(
		'each alert keeps WooCommerce\'s priority and argument count, and there is one of each',
		array( 'woocommerce_new_order:1:1', 'woocommerce_new_order:10:2', 'woocommerce_new_order:20:1', 'woocommerce_order_status_changed:1:1', 'woocommerce_order_status_changed:10:4', 'woocommerce_order_status_changed:20:1' ) === cv_t_slots()
	);
	cv_t_place( $real );
	cv_t_check( 'the next real order in the same request alerts the store', array( 'new:10', 'status:10', 'new:10', 'status:10' ) === $push->alerts );

	$sub = new WC_Order( 50, 'stripe', array( CheckView::PARAM_TEST_ID => TEST_UUID ) );
	list( $push ) = cv_t_boot();
	cv_t_place( $sub );
	cv_t_check( 'a sub-order that only carries the test id does not', array() === $push->alerts );
	list( $push ) = cv_t_boot();
	cv_t_place( new WC_Order( 60, 'stripe', array( CheckView::PARAM_TEST_ID => 'not-a-uuid' ) ) );
	cv_t_check( 'a malformed test id is not a mark', array( 'new:60', 'status:60' ) === $push->alerts );

	// An order saved while another order's hook is running: before WooCommerce's
	// priority (5), where the outer alert is still to come, and after it (20).
	foreach ( array( 5, 20 ) as $at ) {
		foreach ( array( array( $test, $real ), array( $real, $test ), array( $test, $sub ) ) as $pair ) {
			list( $outer, $inner ) = $pair;
			list( $push )          = cv_t_boot();
			add_action(
				'woocommerce_new_order',
				function ( $order_id ) use ( $outer, $inner ) {
					if ( $outer->get_id() === $order_id ) {
						do_action( 'woocommerce_new_order', $inner->get_id(), $inner );
					}
				},
				$at
			);
			do_action( 'woocommerce_new_order', $outer->get_id(), $outer );
			$expected = in_array( $real, $pair, true ) ? array( 'new:10' ) : array();
			cv_t_check( "order {$inner->get_id()} inside order {$outer->get_id()}'s run at priority $at: one alert per real order, none per test order", $expected === $push->alerts );
		}
	}

	// Three deep: a test order saves a real one, which saves another real one.
	$real2        = new WC_Order( 11 );
	list( $push ) = cv_t_boot();
	add_action(
		'woocommerce_new_order',
		function ( $order_id ) use ( $real, $real2 ) {
			if ( 20 === $order_id ) {
				do_action( 'woocommerce_new_order', 10, $real );
			} elseif ( 10 === $order_id ) {
				do_action( 'woocommerce_new_order', 11, $real2 );
			}
		},
		5
	);
	do_action( 'woocommerce_new_order', 20, $test );
	cv_t_check( 'a test order that saves a real order that saves another: both real orders alert, the test order does not', array( 'new:11', 'new:10' ) === $push->alerts );

	// A real order's run throws inside a test order's run (WooCommerce catches it).
	list( $push ) = cv_t_boot();
	add_action(
		'woocommerce_new_order',
		function ( $order_id ) use ( $real ) {
			if ( 20 === $order_id ) {
				try {
					do_action( 'woocommerce_new_order', 10, $real );
				} catch ( RuntimeException $e ) {
					array_pop( $GLOBALS['wp_current_filter'] );
				}
			} elseif ( 10 === $order_id ) {
				throw new RuntimeException( 'x' );
			}
		},
		5
	);
	do_action( 'woocommerce_new_order', 20, $test );
	cv_t_check( 'a nested run that throws does not bring the test order\'s alert back', array() === $push->alerts );

	// A callback that throws on a test order.
	list( $push ) = cv_t_boot();
	add_action(
		'woocommerce_new_order',
		function ( $order_id ) {
			if ( 20 === $order_id ) {
				throw new RuntimeException( 'x' );
			}
		},
		15
	);
	try {
		do_action( 'woocommerce_new_order', 20, $test );
	} catch ( RuntimeException $e ) {
		array_pop( $GLOBALS['wp_current_filter'] );
	}
	do_action( 'woocommerce_new_order', 10, $real );
	cv_t_check( 'after a callback threw on a test order, the next real order alerts the store', array( 'new:10' ) === $push->alerts );

	$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
	list( $push ) = cv_t_boot();
	cv_t_place( $test );
	cv_t_check( 'the incident kill switch turns the guard off', array( 'new:20', 'status:20' ) === $push->alerts );
	$GLOBALS['cv_t_options'] = array();

	// The order is not marked yet; only the live test request knows it.
	$unmarked = new WC_Order( 40, 'cod', array(), TEST_UUID . '@test-mail.checkview.io' );
	list( $push ) = cv_t_boot();
	cv_t_place( $unmarked );
	cv_t_check( 'outside a test request a test inbox alone is not proof', array( 'new:40', 'status:40' ) === $push->alerts );
	define( 'CHECKVIEW_TEST_ID', TEST_UUID );
	list( $push ) = cv_t_boot();
	cv_t_place( $unmarked );
	cv_t_check( 'in the test\'s own request its order is recognised before it is marked', array() === $push->alerts );
	cv_t_place( $real );
	cv_t_check( 'a real order saved during a test request still alerts the store', array( 'new:10', 'status:10' ) === $push->alerts );
}

echo "\n";
$GLOBALS['cv_t_done'] = true;
if ( $cv_t_failures ) {
	echo "$cv_t_failures of $cv_t_count checks FAILED\n";
	exit( 1 );
}
echo "All $cv_t_count checks passed\n";
